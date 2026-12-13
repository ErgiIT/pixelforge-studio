<?php

namespace App\Actions\Credits;

use App\Enums\CreditTransactionType;
use App\Models\CreditTransaction;
use App\Models\User;
use App\Support\Nanodollars;
use Illuminate\Support\Facades\DB;

/**
 * A fake purchase: no payment provider, but it is recorded like a real one,
 * so the balance always equals the sum of the user's transactions.
 */
final class PurchaseCredits
{
    /** @var list<int> */
    public const PACKAGES_IN_DOLLARS = [1, 5, 20];

    public function execute(User $user, int $dollars): CreditTransaction
    {
        $amountNano = $dollars * Nanodollars::PER_DOLLAR;

        return DB::transaction(function () use ($user, $amountNano): CreditTransaction {
            User::query()->whereKey($user->id)->increment('balance_nano', $amountNano);

            return CreditTransaction::create([
                'user_id' => $user->id,
                'type' => CreditTransactionType::Purchase,
                'amount_nano' => $amountNano,
            ]);
        });
    }
}
