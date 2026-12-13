<?php

namespace App\Actions\Generations;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for lost webhooks and lost jobs. Runs every minute.
 */
final class ReconcileGenerations
{
    public const STALE_AFTER_SECONDS = 60;

    public const RESUBMIT_AFTER_MINUTES = 5;

    /** Pixelforge allows 60 requests a minute for the whole account; leave room for submits. */
    public const MAX_POLLS_PER_RUN = 20;

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly ApplyGenerationState $applyState,
    ) {}

    /**
     * @return array{polled: int, resubmitted: int}
     */
    public function execute(): array
    {
        return [
            'polled' => $this->pollStale(),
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

                continue;
            }

            $this->applyState->execute($generation, $response->json());
            $polled++;
        }

        return $polled;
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
