<?php

namespace App\Jobs;

use App\Actions\Generations\ApplyGenerationState;
use App\Actions\Generations\FailGenerationSubmission;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one generation to Pixelforge. Every attempt uses the same Idempotency-Key,
 * so retrying after a timeout can never create (or bill) a second generation.
 */
class SubmitGenerationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Releases count as attempts. Backoff grows to 60s, so 10 tries wait about 5 minutes in total. */
    public int $tries = 10;

    public int $timeout = 30;

    /** One submit job per generation at a time: the reconcile command can't start a second. */
    public int $uniqueFor = 600;

    private const RETRYABLE_CODES = ['rate_limit_exceeded', 'concurrency_limit_exceeded', 'overloaded'];

    public function __construct(public Generation $generation) {}

    public function uniqueId(): string
    {
        return (string) $this->generation->id;
    }

    public function handle(
        PixelforgeClient $client,
        ApplyGenerationState $applyState,
        FailGenerationSubmission $failSubmission,
    ): void {
        $generation = $this->generation->refresh();

        // Already accepted (maybe a webhook matched it by metadata first), or already given up.
        if ($generation->provider_id !== null || $generation->status !== GenerationStatus::Queued) {
            return;
        }

        try {
            $response = $client->createGeneration($generation);
        } catch (ConnectionException) {
            // Safe to retry: same Idempotency-Key, same body.
            $this->release($this->backoffSeconds());

            return;
        }

        if ($response->status() === 202) {
            $applyState->execute($generation, $response->json());

            return;
        }

        $code = (string) $response->json('error.code');

        if (in_array($code, self::RETRYABLE_CODES, true) || $response->serverError()) {
            $this->release($this->backoffSeconds(atLeast: $this->retryAfter($response)));

            return;
        }

        $message = match ($code) {
            'daily_limit_exceeded' => 'Daily limit reached, try again after midnight UTC.',
            'content_policy_violation' => "Your prompt was rejected by the content policy. You weren't charged.",
            default => (string) ($response->json('error.message') ?? 'Pixelforge refused the request.'),
        };

        if (! in_array($code, ['daily_limit_exceeded', 'content_policy_violation'], true)) {
            // 401 / 409 / 422: these are our bugs, not the user's.
            Log::error('Pixelforge rejected a generation.', [
                'generation_id' => $generation->id,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
        }

        $failSubmission->execute($generation, $code !== '' ? $code : 'http_'.$response->status(), $message);
    }

    /**
     * Retries ran out (or an unexpected exception). Free for the user.
     */
    public function failed(?Throwable $exception): void
    {
        Log::warning('Gave up submitting generation.', [
            'generation_id' => $this->generation->id,
            'error' => $exception?->getMessage(),
        ]);

        app(FailGenerationSubmission::class)->execute(
            $this->generation,
            FailGenerationSubmission::ERROR_CODE,
            "Pixelforge was too busy to accept this generation. You weren't charged.",
        );
    }

    /**
     * 2, 4, 8 … up to 60 seconds (never less than Retry-After), plus up to 1 second
     * of jitter so queued retries don't all hit Pixelforge in the same second.
     */
    private function backoffSeconds(int $atLeast = 0): int
    {
        return max($atLeast, min(2 ** $this->attempts(), 60)) + random_int(0, 1);
    }

    private function retryAfter(Response $response): int
    {
        return max((int) $response->header('Retry-After'), 1);
    }
}
