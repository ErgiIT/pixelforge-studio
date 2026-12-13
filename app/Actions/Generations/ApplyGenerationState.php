<?php

namespace App\Actions\Generations;

use App\Actions\Pricing\ApplyMarkup;
use App\Actions\Pricing\CalculateGenerationCost;
use App\Data\Rates;
use App\Data\TokenUsage;
use App\Enums\CreditTransactionType;
use App\Enums\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The one place a generation's status changes after Pixelforge has it.
 * The webhook, the poller and the submit job all call this, possibly at the same time.
 *
 * Rules:
 * - Lock the row, so two callers can't both see "processing" and both charge.
 * - Never move backwards (queued 0 → processing 1 → succeeded/failed 2).
 * - Final states never change, except our own local `submit_failed`:
 *   if Pixelforge sends news about it, Pixelforge is right.
 */
final class ApplyGenerationState
{
    public function __construct(
        private readonly CalculateGenerationCost $calculateCost,
        private readonly ApplyMarkup $applyMarkup,
    ) {}

    /**
     * @param  array<string, mixed>  $object  A Pixelforge generation object.
     */
    public function execute(Generation $generation, array $object): Generation
    {
        $incoming = GenerationStatus::tryFrom((string) ($object['status'] ?? ''))
            ?? throw new InvalidArgumentException('Pixelforge object has an unknown status.');

        return DB::transaction(function () use ($generation, $object, $incoming): Generation {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($locked->provider_id !== null && $locked->provider_id !== $object['id']) {
                Log::warning('Pixelforge object does not belong to this generation.', [
                    'generation_id' => $locked->id,
                    'provider_id' => $locked->provider_id,
                    'object_id' => $object['id'],
                ]);

                return $locked;
            }

            $overridesLocalFailure = $locked->error_code === FailGenerationSubmission::ERROR_CODE;

            $locked->provider_id ??= $object['id'];
            $locked->rates ??= $object['rates'] ?? null;
            $locked->submitted_at ??= self::time($object['created_at'] ?? null);

            if (! $overridesLocalFailure && $incoming->rank() <= $locked->status->rank()) {
                $locked->save(); // only fills in missing ids/rates

                return $locked;
            }

            if ($overridesLocalFailure) {
                $locked->fill([
                    'error_code' => null,
                    'error_message' => null,
                    'provider_cost_nano' => null,
                    'charge_nano' => null,
                    'completed_at' => null,
                ]);
            }

            match ($incoming) {
                GenerationStatus::Queued => null,
                GenerationStatus::Processing => $locked->started_at = self::time($object['started_at'] ?? null),
                GenerationStatus::Succeeded => $this->succeed($locked, $object),
                GenerationStatus::Failed => $this->fail($locked, $object),
            };

            $locked->status = $incoming;
            $locked->save();

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function succeed(Generation $generation, array $object): void
    {
        $usage = TokenUsage::fromArray($object['usage'] ?? []);
        // Always the rates fixed on the generation at creation, never today's prices.
        $rates = Rates::fromArray($object['rates'] ?? $generation->rates ?? []);

        $providerCost = $this->calculateCost->execute($usage, $rates);
        $charge = $this->applyMarkup->execute($providerCost);

        $generation->fill([
            'usage' => $usage->toArray(),
            'rates' => $rates->toArray(),
            'image_url' => $object['image_url'] ?? null,
            'image_url_expires_at' => self::time($object['image_url_expires_at'] ?? null),
            'started_at' => $generation->started_at ?? self::time($object['started_at'] ?? null),
            'completed_at' => self::time($object['completed_at'] ?? null),
            'provider_cost_nano' => $providerCost,
            'charge_nano' => $charge,
        ]);

        // The unique index on (generation_id, type) is the last line of defence:
        // a second charge throws and rolls this whole transaction back.
        CreditTransaction::create([
            'user_id' => $generation->user_id,
            'generation_id' => $generation->id,
            'type' => CreditTransactionType::Charge,
            'amount_nano' => -$charge,
        ]);

        if ($generation->user_id !== null) {
            User::query()->whereKey($generation->user_id)->decrement('balance_nano', $charge);
        }
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function fail(Generation $generation, array $object): void
    {
        $generation->fill([
            'error_code' => $object['error']['code'] ?? 'generation_failed',
            'error_message' => $object['error']['message'] ?? null,
            'started_at' => $generation->started_at ?? self::time($object['started_at'] ?? null),
            'completed_at' => self::time($object['completed_at'] ?? null),
            'provider_cost_nano' => 0,
            'charge_nano' => 0,
        ]);
    }

    private static function time(mixed $value): ?Carbon
    {
        return is_string($value) ? Carbon::parse($value)->utc() : null;
    }
}
