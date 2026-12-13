<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Http;

function runSubmitJob(Generation $generation): SubmitGenerationJob
{
    $job = (new SubmitGenerationJob($generation))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

function pixelforgeError(string $code, int $status, array $headers = []): Response|PromiseInterface
{
    return Http::response(['error' => ['type' => 'x', 'code' => $code, 'message' => "Pixelforge says {$code}"]], $status, $headers);
}

beforeEach(function () {
    $this->user = User::factory()->create(['balance_nano' => 1_000_000_000]);
    $this->generation = Generation::factory()->for($this->user)->create([
        'reference_images' => ['https://example.com/a.png'],
    ]);
});

it('sends the idempotency key, metadata and stored parameters', function () {
    Http::fake(['*/generations' => Http::response(pixelforgeObject($this->generation, ['id' => 'gen_abc']), 202)]);

    $job = runSubmitJob($this->generation);

    Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key', $this->generation->idempotency_key)
        && $request->hasHeader('Authorization', 'Bearer pf_test_key')
        && $request['metadata'] === [
            'generation_id' => (string) $this->generation->id,
            'idempotency_key' => $this->generation->idempotency_key, // unique across environments, unlike the id
        ]
        && $request['prompt'] === $this->generation->prompt
        && $request['reference_images'] === ['https://example.com/a.png']);

    $job->assertNotReleased();
    $generation = $this->generation->fresh();
    expect($generation->provider_id)->toBe('gen_abc')
        ->and($generation->rates)->toBe(pricingResponse()['rates'])
        ->and($generation->submitted_at)->not->toBeNull()
        ->and($generation->status)->toBe(GenerationStatus::Queued);
});

it('applies a 202 that is already further along', function () {
    // An idempotent replay can return the generation as it is now.
    Http::fake(['*/generations' => Http::response(succeededObject($this->generation), 202)]);

    runSubmitJob($this->generation);

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(CreditTransaction::count())->toBe(1);
});

it('waits at least Retry-After when Pixelforge is busy', function (string $code, int $status, int $retryAfter) {
    Http::fake(['*/generations' => pixelforgeError($code, $status, ['Retry-After' => (string) $retryAfter])]);

    $job = runSubmitJob($this->generation);

    $job->assertReleased();
    expect($job->job->releaseDelay)->toBeGreaterThanOrEqual($retryAfter)->toBeLessThanOrEqual($retryAfter + 1)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Queued);
})->with([
    '503 overloaded' => ['overloaded', 503, 2],
    '429 concurrency' => ['concurrency_limit_exceeded', 429, 5],
    '429 rate limit' => ['rate_limit_exceeded', 429, 30],
]);

it('retries after a timeout', function () {
    Http::fake(['*/generations' => fn () => throw new ConnectionException('timed out')]);

    runSubmitJob($this->generation)->assertReleased();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Queued);
});

it('fails for free on a content policy rejection', function () {
    Http::fake(['*/generations' => pixelforgeError('content_policy_violation', 400)]);

    runSubmitJob($this->generation)->assertNotReleased();

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe('content_policy_violation')
        ->and($generation->error_message)->toContain("weren't charged")
        ->and($generation->charge_nano)->toBe(0)
        ->and(CreditTransaction::count())->toBe(0)
        ->and($this->user->fresh()->availableBalanceNano())->toBe(1_000_000_000);
});

it('fails when the daily limit is reached', function () {
    Http::fake(['*/generations' => pixelforgeError('daily_limit_exceeded', 429)]);

    runSubmitJob($this->generation)->assertNotReleased();

    expect($this->generation->fresh())
        ->status->toBe(GenerationStatus::Failed)
        ->error_message->toBe('Daily limit reached, try again after midnight UTC.');
});

it('does not send a generation Pixelforge already has', function () {
    Http::fake();
    $this->generation->update(['provider_id' => 'gen_known']);

    runSubmitJob($this->generation);

    Http::assertNothingSent();
});

it('marks the generation submit_failed when retries run out', function () {
    (new SubmitGenerationJob($this->generation))->failed(new MaxAttemptsExceededException('too many'));

    expect($this->generation->fresh())
        ->status->toBe(GenerationStatus::Failed)
        ->error_code->toBe('submit_failed')
        ->charge_nano->toBe(0);
});

it('trusts Pixelforge over a local submit_failed', function () {
    (new SubmitGenerationJob($this->generation))->failed(new MaxAttemptsExceededException('too many'));

    // Pixelforge had accepted it after all; its webhook finds it by metadata.
    postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();

    expect($this->generation->fresh())
        ->status->toBe(GenerationStatus::Succeeded)
        ->error_code->toBeNull()
        ->charge_nano->toBe(211_350_000)
        ->and(CreditTransaction::count())->toBe(1);
});
