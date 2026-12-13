<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\CreditTransaction;
use App\Models\Generation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('polls generations with no news for a minute and applies the result', function () {
    $stale = Generation::factory()->submitted()->create(['status' => GenerationStatus::Processing]);
    Http::fake(['*/generations/*' => Http::response(succeededObject($stale))]);

    $this->travel(2)->minutes();
    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/generations/'.$stale->provider_id));
    expect($stale->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(CreditTransaction::count())->toBe(1);
});

it('leaves recently updated generations alone', function () {
    Http::fake();
    Generation::factory()->submitted()->create(['status' => GenerationStatus::Processing]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('stops polling when rate limited', function () {
    Generation::factory()->submitted()->count(3)->create(['status' => GenerationStatus::Processing]);
    Http::fake(['*/generations/*' => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429)]);

    $this->travel(2)->minutes();
    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSentCount(1);
});

it('resubmits generations that were never sent after 5 minutes', function () {
    Queue::fake();
    $lost = Generation::factory()->create();

    $this->travel(4)->minutes();
    $recent = Generation::factory()->create();
    $this->travel(2)->minutes();

    $this->artisan('generations:reconcile')->assertSuccessful();

    Queue::assertPushed(SubmitGenerationJob::class, 1);
    Queue::assertPushed(SubmitGenerationJob::class, fn ($job) => $job->generation->is($lost));
    Queue::assertNotPushed(SubmitGenerationJob::class, fn ($job) => $job->generation->is($recent));
});
