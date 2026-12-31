<?php

use App\Actions\Generations\FailGenerationSubmission;
use App\Actions\Generations\ReconcileGenerations;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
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

/**
 * Our submit gave up (timeouts, then 429s), but Pixelforge had created it on the first try.
 * We have no provider_id, so only the list endpoint's metadata can find it.
 */
function lostSubmission(array $attributes = []): Generation
{
    return Generation::factory()->create(array_merge([
        'status' => GenerationStatus::Failed,
        'error_code' => FailGenerationSubmission::ERROR_CODE,
        'provider_cost_nano' => 0,
        'charge_nano' => 0,
        'completed_at' => now(),
    ], $attributes));
}

it('finds a submit_failed generation Pixelforge did create, and charges it', function () {
    $user = User::factory()->create(['balance_nano' => 1_000_000_000]);
    $lost = lostSubmission(['user_id' => $user->id]);
    $other = Generation::factory()->make(['id' => 999_999]);
    Http::fake(['*/generations?*' => Http::response([
        'object' => 'list',
        'data' => [
            succeededObject($other, ['id' => 'gen_someone_else', 'metadata' => ['generation_id' => '999999']]),
            succeededObject($lost, ['id' => 'gen_found']),
        ],
        'has_more' => false,
        'next_cursor' => null,
    ])]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    $lost->refresh();
    expect($lost->status)->toBe(GenerationStatus::Succeeded)
        ->and($lost->provider_id)->toBe('gen_found')
        ->and($lost->error_code)->toBeNull()
        ->and($lost->charge_nano)->toBe(211_350_000)
        ->and($user->refresh()->balance_nano)->toBe(1_000_000_000 - 211_350_000)
        ->and(CreditTransaction::count())->toBe(1);
});

it('leaves a submit_failed generation failed when Pixelforge never created it', function () {
    $lost = lostSubmission();
    Http::fake(['*/generations?*' => Http::response(['object' => 'list', 'data' => [], 'has_more' => false, 'next_cursor' => null])]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    expect($lost->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and(CreditTransaction::count())->toBe(0);
    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_contains($request->url(), '/generations?'));
    Http::assertNotSent(fn ($request) => $request->method() === 'POST'); // never resend: that would create and bill it now
});

it('stops looking for submit_failed generations after 24 hours, and sends nothing when there are none', function () {
    lostSubmission(['created_at' => now()->subHours(25)]);
    lostSubmission(['error_code' => 'content_policy_violation']); // Pixelforge refused it: nothing to find
    Http::fake();

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('follows the cursor to the next page to find a lost submission', function () {
    $lost = lostSubmission();
    $other = Generation::factory()->make(['id' => 999_999]);
    Http::fake(['*/generations?*' => Http::sequence()
        ->push([
            'object' => 'list',
            'data' => [pixelforgeObject($other, ['id' => 'gen_newer', 'metadata' => ['generation_id' => '999999'], 'created_at' => now()->toIso8601String()])],
            'has_more' => true,
            'next_cursor' => 'page2',
        ])
        ->push([
            'object' => 'list',
            'data' => [succeededObject($lost, ['id' => 'gen_found'])],
            'has_more' => false,
            'next_cursor' => null,
        ])]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'cursor=page2'));
    expect($lost->fresh()->status)->toBe(GenerationStatus::Succeeded);
});

it('takes turns, so 20 rows Pixelforge never resolves cannot block the others forever', function () {
    $stuck = Generation::factory()->submitted()->count(ReconcileGenerations::MAX_POLLS_PER_RUN)
        ->create(['status' => GenerationStatus::Processing]);
    $this->travel(1)->seconds();
    $waiting = Generation::factory()->submitted()->create(['status' => GenerationStatus::Processing]);
    Http::fake(fn ($request) => str_ends_with($request->url(), '/'.$waiting->provider_id)
        ? Http::response(succeededObject($waiting))
        : Http::response(['error' => ['code' => 'not_found']], 404));

    $this->travel(2)->minutes();
    $this->artisan('generations:reconcile')->assertSuccessful();
    expect($waiting->fresh()->status)->toBe(GenerationStatus::Processing); // the 20 oldest went first

    $this->travel(2)->minutes();
    $this->artisan('generations:reconcile')->assertSuccessful();
    expect($waiting->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($stuck->first()->fresh()->status)->toBe(GenerationStatus::Processing); // never auto-failed
});

it('skips a row whose Pixelforge object it cannot read, and still polls the rest and resubmits', function () {
    Queue::fake();
    $bad = Generation::factory()->submitted()->create(['status' => GenerationStatus::Processing]);
    $this->travel(1)->seconds();
    $good = Generation::factory()->submitted()->create(['status' => GenerationStatus::Processing]);
    $unsent = Generation::factory()->create();
    Http::fake(fn ($request) => str_ends_with($request->url(), '/'.$bad->provider_id)
        ? Http::response(succeededObject($bad, ['usage' => ['output_tokens' => -5]]))
        : Http::response(succeededObject($good)));

    $this->travel(6)->minutes();
    $this->artisan('generations:reconcile')->assertSuccessful();

    expect($bad->fresh()->status)->toBe(GenerationStatus::Processing)
        ->and($good->fresh()->status)->toBe(GenerationStatus::Succeeded);
    Queue::assertPushed(SubmitGenerationJob::class, fn ($job) => $job->generation->is($unsent));
});

it('is scheduled hourly, so the database can sleep, with an overlap lock that expires after 5 minutes, not 24 hours', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'generations:reconcile'));

    // A deploy that kills a run mid-way would otherwise switch the safety net off for a day.
    expect($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5);
});

it('does not match another environment\'s generation that happens to have the same id', function () {
    // Same Pixelforge account, so the list also shows local/staging generations; their ids start at 1 too.
    $user = User::factory()->create(['balance_nano' => 1_000_000_000]);
    $lost = lostSubmission(['user_id' => $user->id]);
    Http::fake(['*/generations?*' => Http::response([
        'object' => 'list',
        'data' => [succeededObject($lost, [
            'id' => 'gen_from_local',
            'metadata' => ['generation_id' => (string) $lost->id, 'idempotency_key' => 'another-environments-uuid'],
        ])],
        'has_more' => false,
        'next_cursor' => null,
    ])]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    expect($lost->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($lost->fresh()->provider_id)->toBeNull()
        ->and($user->refresh()->balance_nano)->toBe(1_000_000_000)
        ->and(CreditTransaction::count())->toBe(0);
});

it('resumes from where it stopped, so a lost submission deeper than 3 pages is still found', function () {
    $lost = lostSubmission();
    $this->travel(1)->minutes(); // everything below was created after it
    $others = Generation::factory()->count(4)->make();
    $page = fn (int $n, bool $hasMore, array $data) => Http::response([
        'object' => 'list', 'data' => $data, 'has_more' => $hasMore, 'next_cursor' => $hasMore ? 'p'.($n + 1) : null,
    ]);
    $filler = fn (int $n) => [pixelforgeObject($others[$n], [
        'id' => 'gen_other_'.$n,
        'metadata' => ['generation_id' => 'x'.$n, 'idempotency_key' => 'other-'.$n],
        'created_at' => now()->toIso8601String(),
    ])];
    Http::fake(['*/generations?*' => function ($request) use ($page, $filler, $lost) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match ($query['cursor'] ?? 'p1') {
            'p1' => $page(1, true, $filler(0)),
            'p2' => $page(2, true, $filler(1)),
            'p3' => $page(3, true, $filler(2)),
            'p4' => $page(4, false, [succeededObject($lost, ['id' => 'gen_deep'])]),
        };
    }]);

    $this->artisan('generations:reconcile')->assertSuccessful();
    expect($lost->fresh()->status)->toBe(GenerationStatus::Failed); // 3 pages per run

    $this->artisan('generations:reconcile')->assertSuccessful();
    expect($lost->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($lost->fresh()->provider_id)->toBe('gen_deep');
});
