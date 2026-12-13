<?php

namespace App\Actions\Generations;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Safety net for lost webhooks and lost jobs. Runs every minute.
 */
final class ReconcileGenerations
{
    public const STALE_AFTER_SECONDS = 60;

    public const RESUBMIT_AFTER_MINUTES = 5;

    /** Pixelforge allows 60 requests a minute for the whole account; leave room for submits. */
    public const MAX_POLLS_PER_RUN = 20;

    /** How long a local submit_failed may still turn out to exist at Pixelforge. */
    public const LOST_LOOKBACK_HOURS = 24;

    /** Pages of 100 from GET /v1/generations per run, newest first. */
    public const MAX_LIST_PAGES = 3;

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly ApplyGenerationState $applyState,
    ) {}

    /**
     * @return array{polled: int, recovered: int, resubmitted: int}
     */
    public function execute(): array
    {
        return [
            'polled' => $this->pollStale(),
            'recovered' => $this->recoverLostSubmissions(),
            'resubmitted' => $this->resubmitUnsent(),
        ];
    }

    /**
     * Unfinished generations Pixelforge has, with no news for a minute: ask Pixelforge directly.
     */
    private function pollStale(): int
    {
        $stale = Generation::query()
            ->whereIn('status', GenerationStatus::unfinished())
            ->whereNotNull('provider_id')
            ->where('updated_at', '<=', now()->subSeconds(self::STALE_AFTER_SECONDS))
            ->orderBy('updated_at')
            ->limit(self::MAX_POLLS_PER_RUN)
            ->get();

        $polled = 0;

        foreach ($stale as $generation) {
            try {
                $response = $this->client->getGeneration($generation->provider_id);
            } catch (ConnectionException) {
                break; // Pixelforge unreachable: try again next minute.
            }

            if ($response->status() === 429) {
                break; // Rate limited: stop and try again next minute.
            }

            if (! $response->successful()) {
                Log::warning('Could not poll generation.', [
                    'generation_id' => $generation->id,
                    'status' => $response->status(),
                ]);
            } elseif ($this->apply($generation, $response->json())) {
                $polled++;
            }

            // Move it to the back of the line even when nothing changed, so rows Pixelforge
            // never resolves take turns instead of filling every run. Never auto-fail them:
            // Pixelforge may still finish and bill it.
            Generation::query()->whereKey($generation->id)->update(['updated_at' => now()]);
        }

        return $polled;
    }

    /**
     * We gave up submitting (submit_failed), but an early attempt may have reached Pixelforge
     * and only the response was lost. If its webhook is lost too, nothing else would ever
     * find it: Pixelforge would bill us and the user would never be charged.
     * We have no provider_id, so look it up by our metadata.generation_id in the list.
     * Never resend the POST: if Pixelforge never created it, that would create and bill it now.
     */
    private function recoverLostSubmissions(): int
    {
        $lost = Generation::query()
            ->where('status', GenerationStatus::Failed)
            ->where('error_code', FailGenerationSubmission::ERROR_CODE)
            ->whereNull('provider_id')
            ->where('created_at', '>=', now()->subHours(self::LOST_LOOKBACK_HOURS))
            ->get()
            ->keyBy(fn (Generation $generation): string => (string) $generation->id);

        if ($lost->isEmpty()) {
            return 0;
        }

        // Pixelforge creates it after we do, so nothing older than our oldest row can match.
        $oldest = $lost->min('created_at')->copy()->subMinute();
        $recovered = 0;
        $cursor = null;

        for ($page = 0; $page < self::MAX_LIST_PAGES && $lost->isNotEmpty(); $page++) {
            try {
                $response = $this->client->listGenerations($cursor);
            } catch (ConnectionException) {
                break;
            }

            if (! $response->successful()) {
                break;
            }

            $objects = (array) $response->json('data', []);

            foreach ($objects as $object) {
                $id = (string) ($object['metadata']['generation_id'] ?? '');

                if ($lost->has($id) && $this->apply($lost->pull($id), $object)) {
                    $recovered++;
                }
            }

            $last = end($objects);
            $pastOldest = is_array($last) && isset($last['created_at'])
                && Carbon::parse($last['created_at'])->lt($oldest);

            if (! $response->json('has_more') || $pastOldest) {
                break;
            }

            $cursor = (string) $response->json('next_cursor');
        }

        return $recovered;
    }

    /**
     * One bad Pixelforge object must not stop the whole run (and the resubmit step after it).
     *
     * @param  array<string, mixed>  $object
     */
    private function apply(Generation $generation, array $object): bool
    {
        try {
            $this->applyState->execute($generation, $object);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Still queued locally with no provider_id after 5 minutes: the job was probably lost.
     * Sending again is safe because the Idempotency-Key is the same. If a submit job is
     * still waiting to retry, ShouldBeUnique drops this dispatch.
     */
    private function resubmitUnsent(): int
    {
        $unsent = Generation::query()
            ->where('status', GenerationStatus::Queued)
            ->whereNull('provider_id')
            ->where('created_at', '<=', now()->subMinutes(self::RESUBMIT_AFTER_MINUTES))
            ->get();

        foreach ($unsent as $generation) {
            SubmitGenerationJob::dispatch($generation);
        }

        return $unsent->count();
    }
}
