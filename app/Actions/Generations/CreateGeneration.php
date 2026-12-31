<?php

namespace App\Actions\Generations;

use App\Actions\Pricing\EstimateGenerationCost;
use App\Actions\Pricing\GetPricingTable;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Support\Nanodollars;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Saves a generation locally (queued, not yet sent) and queues the call to Pixelforge.
 */
final class CreateGeneration
{
    public function __construct(
        private readonly GetPricingTable $getPricingTable,
        private readonly EstimateGenerationCost $estimateCost,
    ) {}

    /**
     * @param  list<string>  $referenceImages
     *
     * @throws ValidationException when a daily limit is reached or the user can't afford the maximum cost.
     */
    public function execute(
        User $user,
        string $prompt,
        GenerationSize $size,
        GenerationQuality $quality,
        array $referenceImages = [],
    ): Generation {
        $estimate = $this->estimateCost->execute(
            $this->getPricingTable->execute(),
            $prompt,
            $quality,
            $size,
            count($referenceImages),
        );

        $generation = DB::transaction(function () use ($user, $prompt, $size, $quality, $referenceImages, $estimate): Generation {
            // Lock the user so two quick submits can't both spend the same credit.
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->ensureWithinDailyLimits($locked);
            $available = $locked->availableBalanceNano();

            if ($available < $estimate->maxChargeNano) {
                throw ValidationException::withMessages([
                    'balance' => sprintf(
                        'This could cost up to %s; you have %s available.',
                        Nanodollars::format($estimate->maxChargeNano),
                        Nanodollars::format(max($available, 0)),
                    ),
                ]);
            }

            return $locked->generations()->create([
                'idempotency_key' => (string) Str::uuid(),
                'status' => GenerationStatus::Queued,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $quality,
                'reference_images' => array_values($referenceImages),
                'estimated_nano' => $estimate->expectedChargeNano,
                'max_nano' => $estimate->maxChargeNano,
            ]);
        });

        SubmitGenerationJob::dispatch($generation);

        return $generation;
    }

    private function ensureWithinDailyLimits(User $user): void
    {
        $perUser = config('billing.daily_generations_per_user');

        if ($user->generations()->where('created_at', '>=', today())->count() >= $perUser) {
            throw ValidationException::withMessages([
                'balance' => "You can create {$perUser} images a day. Please try again tomorrow.",
            ]);
        }

        if (Generation::query()->where('created_at', '>=', today())->count() >= config('billing.daily_generations_total')) {
            throw ValidationException::withMessages([
                'balance' => 'The studio has reached its daily image limit. Please try again tomorrow.',
            ]);
        }
    }
}
