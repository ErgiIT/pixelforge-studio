<?php

use App\Enums\CreditTransactionType;
use App\Enums\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

it('adds a purchase transaction and increases the balance', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from('/generate')->post('/credits', ['dollars' => 5])->assertRedirect('/generate');

    expect($user->fresh()->balance_nano)->toBe(5_000_000_000)
        ->and(CreditTransaction::sole())
        ->type->toBe(CreditTransactionType::Purchase)
        ->amount_nano->toBe(5_000_000_000)
        ->generation_id->toBeNull();
});

it('only sells the offered packages', function (mixed $dollars) {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/credits', ['dollars' => $dollars])->assertStatus(422);

    expect($user->fresh()->balance_nano)->toBe(0);
})->with([3, -5, 1000, 'abc']);

it('sends guests to the login page', function () {
    $this->post('/credits', ['dollars' => 5])->assertRedirect('/login');
});

it('keeps the balance equal to the sum of the transactions', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post('/credits', ['dollars' => 1]);
    $this->actingAs($user)->post('/credits', ['dollars' => 20]);

    $generation = Generation::factory()->submitted()->for($user)->create(['status' => GenerationStatus::Processing]);
    postWebhook(webhookEvent(succeededObject($generation)))->assertNoContent();

    expect($user->fresh()->balance_nano)
        ->toBe((int) $user->creditTransactions()->sum('amount_nano'))
        ->toBe(21_000_000_000 - 211_350_000);
});

it('shows balance, held credit and packages on the Generate page', function () {
    Http::fake(['*/pricing' => Http::response(pricingResponse())]);
    $user = User::factory()->create(['balance_nano' => 1_000_000_000]);
    Generation::factory()->for($user)->create(['max_nano' => 86_287_500]);

    $this->actingAs($user)->get('/generate')
        ->assertInertia(fn (Assert $page) => $page
            ->where('balance.formatted', '$1.00')
            ->where('reserved.formatted', '$0.0862875')
            ->where('available.formatted', '$0.9137125')
            ->where('creditPackages', [1, 5, 20]));
});
