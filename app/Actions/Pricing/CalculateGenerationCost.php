<?php

namespace App\Actions\Pricing;

use App\Data\Rates;
use App\Data\TokenUsage;
use App\Enums\TokenType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Pixelforge's cost in nanodollars: Σ tokens × rate.
 * Always pass the rates stored on the generation, never today's price list.
 */
final class CalculateGenerationCost
{
    /**
     * Rate is USD per 1M tokens, so one token costs rate × 1,000 nanodollars.
     */
    private const NANO_PER_TOKEN_PER_RATE_UNIT = 1_000;

    public function execute(TokenUsage $usage, Rates $rates): int
    {
        $total = BigDecimal::zero();

        foreach (TokenType::cases() as $type) {
            $total = $total->plus(
                BigDecimal::of($usage->get($type))
                    ->multipliedBy($rates->get($type))
                    ->multipliedBy(self::NANO_PER_TOKEN_PER_RATE_UNIT),
            );
        }

        // Exact today (rates have ≤ 3 decimals). Rounds up only if a future rate has more.
        return $total->toScale(0, RoundingMode::UP)->toInt();
    }
}
