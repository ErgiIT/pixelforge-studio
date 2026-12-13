<?php

namespace App\Actions\Pricing;

use App\Data\GenerationEstimate;
use App\Data\PricingTable;
use App\Data\TokenUsage;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Before submit we only know some token counts exactly:
 *
 * | Type        | Expected                    | Maximum                      |
 * |-------------|-----------------------------|------------------------------|
 * | Input text  | ceil(chars / 4)             | ceil(expected × 1.15)        |
 * | Input image | 765 × reference images      | same                         |
 * | Output      | exact from the pricing table| same                         |
 * | Reasoning   | midpoint of min/max         | max                          |
 *
 * The maximum is what we check the balance against, so a generation can never cost more
 * than the user could afford.
 */
final class EstimateGenerationCost
{
    public function __construct(
        private readonly CalculateGenerationCost $calculateCost,
        private readonly ApplyMarkup $applyMarkup,
    ) {}

    public function execute(
        PricingTable $pricing,
        string $prompt,
        GenerationQuality $quality,
        GenerationSize $size,
        int $referenceImageCount,
    ): GenerationEstimate {
        // Unicode characters, not bytes, as Pixelforge counts them.
        $expectedText = self::ceilDiv(mb_strlen($prompt), $pricing->charactersPerTextToken);
        $maxText = BigDecimal::of($expectedText)
            ->multipliedBy(BigDecimal::one()->plus($pricing->textTokenVariance))
            ->toScale(0, RoundingMode::UP)
            ->toInt();

        $image = $referenceImageCount * $pricing->tokensPerReferenceImage;
        $output = $pricing->outputTokens($quality, $size);

        $reasoningMin = $pricing->reasoningMin($quality);
        $reasoningMax = $pricing->reasoningMax($quality);
        $reasoningExpected = self::ceilDiv($reasoningMin + $reasoningMax, 2);

        $expectedTokens = new TokenUsage($expectedText, $image, $output, $reasoningExpected);
        $maxTokens = new TokenUsage($maxText, $image, $output, $reasoningMax);

        $expectedProvider = $this->calculateCost->execute($expectedTokens, $pricing->rates);
        $maxProvider = $this->calculateCost->execute($maxTokens, $pricing->rates);

        return new GenerationEstimate(
            expectedTokens: $expectedTokens,
            maxTokens: $maxTokens,
            expectedProviderNano: $expectedProvider,
            maxProviderNano: $maxProvider,
            expectedChargeNano: $this->applyMarkup->execute($expectedProvider),
            maxChargeNano: $this->applyMarkup->execute($maxProvider),
        );
    }

    /**
     * Integer ceil(a / b) without going through a float.
     */
    private static function ceilDiv(int $dividend, int $divisor): int
    {
        return intdiv($dividend + $divisor - 1, $divisor);
    }
}
