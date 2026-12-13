<?php

namespace App\Actions\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the user pays: provider cost + markup, rounded UP to a whole nanodollar,
 * so we never undercharge.
 */
final class ApplyMarkup
{
    public function execute(int $providerCostNano): int
    {
        $percent = (int) config('billing.markup_percent');

        return BigDecimal::of($providerCostNano)
            ->multipliedBy(100 + $percent)
            ->dividedBy(100, 0, RoundingMode::UP)
            ->toInt();
    }
}
