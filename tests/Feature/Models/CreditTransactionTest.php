<?php

use App\Enums\CreditTransactionType;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('lets the database refuse a second charge for the same generation', function () {
    $generation = Generation::factory()->submitted()->create();

    // In its own transaction, like the real code: on Postgres a failed insert
    // aborts the surrounding transaction, and this rolls back only to a savepoint.
    $charge = fn () => DB::transaction(fn () => CreditTransaction::create([
        'user_id' => $generation->user_id,
        'generation_id' => $generation->id,
        'type' => CreditTransactionType::Charge,
        'amount_nano' => -46_125_000,
    ]));

    $charge();

    expect($charge)->toThrow(UniqueConstraintViolationException::class);
    expect(CreditTransaction::count())->toBe(1);
});

it('allows many purchases for one user', function () {
    $user = User::factory()->create();

    foreach ([1, 5, 20] as $dollars) {
        CreditTransaction::create([
            'user_id' => $user->id,
            'type' => CreditTransactionType::Purchase,
            'amount_nano' => $dollars * 1_000_000_000,
        ]);
    }

    expect((int) $user->creditTransactions()->sum('amount_nano'))->toBe(26_000_000_000); // Postgres returns sums as strings
});

it('keeps money history when a user is deleted', function () {
    $generation = Generation::factory()->create();

    $generation->user->delete();

    expect($generation->fresh())->not->toBeNull()
        ->and($generation->fresh()->user_id)->toBeNull();
});
