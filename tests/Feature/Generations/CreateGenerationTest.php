<?php

use App\Actions\Generations\CreateGeneration;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// "A lighthouse at dusk", medium, 1024x1024: expected $0.07221875, at most $0.0862875
const MAX_CHARGE = 86_287_500;

function createGeneration(User $user): Generation
{
    return app(CreateGeneration::class)->execute(
        $user,
        'A lighthouse at dusk',
        GenerationSize::Square,
        GenerationQuality::Medium,
    );
}

beforeEach(function () {
    Queue::fake();
    Http::fake(['*/pricing' => Http::response(pricingResponse())]);
});

it('creates a queued generation and queues the submit job', function () {
    $user = User::factory()->create(['balance_nano' => 1_000_000_000]);

    $generation = createGeneration($user);

    expect($generation)
        ->status->toBe(GenerationStatus::Queued)
        ->provider_id->toBeNull()
        ->estimated_nano->toBe(72_218_750)
        ->max_nano->toBe(MAX_CHARGE)
        ->idempotency_key->toBeUuid();

    Queue::assertPushed(SubmitGenerationJob::class, fn ($job) => $job->generation->is($generation));
});

it('refuses when the user cannot afford the maximum, and creates nothing', function () {
    $user = User::factory()->create(['balance_nano' => MAX_CHARGE - 1]);

    expect(fn () => createGeneration($user))->toThrow(
        ValidationException::class,
        'This could cost up to $0.0862875; you have $0.086287499 available.',
    );

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('counts unfinished generations as reserved credit', function () {
    $user = User::factory()->create(['balance_nano' => MAX_CHARGE * 2 - 1]);

    createGeneration($user);

    expect($user->fresh()->availableBalanceNano())->toBe(MAX_CHARGE - 1)
        ->and(fn () => createGeneration($user))->toThrow(ValidationException::class);
});
