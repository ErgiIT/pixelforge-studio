<?php

namespace App\Data;

use App\Enums\TokenType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the Generate page needs to mirror EstimateGenerationCost in TypeScript,
 * as integers only, so the browser never does float maths on money.
 * The server recomputes the estimate on submit; this only drives the live preview.
 */
final class EstimatorConfig
{
    /**
     * @return array<string, mixed>
     */
    public static function fromPricing(PricingTable $pricing): array
    {
        $nanoPerToken = [];

        foreach (TokenType::cases() as $type) {
            // "12.50" per 1M tokens = 12,500 nanodollars per token. Integer while rates have ≤ 3 decimals.
            $nanoPerToken[$type->value] = (string) BigDecimal::of($pricing->rates->get($type))
                ->multipliedBy(1_000)
                ->toScale(0, RoundingMode::UP);
        }

        return [
            'nano_per_token' => $nanoPerToken,
            'rates' => $pricing->rates->toArray(),
            'characters_per_text_token' => $pricing->charactersPerTextToken,
            // 0.15 -> 15, so the browser can do ceil(expected × 115 / 100) with integers.
            'text_token_variance_percent' => BigDecimal::of($pricing->textTokenVariance)
                ->multipliedBy(100)
                ->toScale(0, RoundingMode::UP)
                ->toInt(),
            'tokens_per_reference_image' => $pricing->tokensPerReferenceImage,
            'output' => $pricing->output,
            'reasoning' => $pricing->reasoning,
            'markup_percent' => (int) config('billing.markup_percent'),
        ];
    }
}
