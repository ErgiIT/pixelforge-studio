<?php

namespace App\Data;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use InvalidArgumentException;

/**
 * Parsed GET /v1/pricing. Used only for estimates: billing uses the rates on each generation.
 */
final readonly class PricingTable
{
    /**
     * @param  array<string, array<string, int>>  $output  quality => size => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoning  quality => range
     */
    public function __construct(
        public Rates $rates,
        public int $charactersPerTextToken,
        public string $textTokenVariance,
        public int $tokensPerReferenceImage,
        private array $output,
        private array $reasoning,
    ) {}

    /**
     * @param  array<string, mixed>  $pricing  The raw JSON response.
     */
    public static function fromArray(array $pricing): self
    {
        $tokens = $pricing['tokens'] ?? null;

        if (! is_array($tokens) || ! is_array($pricing['rates'] ?? null)) {
            throw new InvalidArgumentException('Pricing response is missing rates or tokens.');
        }

        $table = new self(
            rates: Rates::fromArray($pricing['rates']),
            charactersPerTextToken: (int) $tokens['characters_per_text_token'],
            // JSON gives 0.15 as a float; its string form "0.15" is exact.
            textTokenVariance: (string) $tokens['text_token_variance'],
            tokensPerReferenceImage: (int) $tokens['per_reference_image'],
            output: $tokens['output'],
            reasoning: $tokens['reasoning'],
        );

        // Fail now, not at estimate time, if a quality or size is missing.
        foreach (GenerationQuality::cases() as $quality) {
            $table->reasoningMin($quality);
            foreach (GenerationSize::cases() as $size) {
                $table->outputTokens($quality, $size);
            }
        }

        return $table;
    }

    public function outputTokens(GenerationQuality $quality, GenerationSize $size): int
    {
        return (int) ($this->output[$quality->value][$size->value]
            ?? throw new InvalidArgumentException("No output tokens for {$quality->value} {$size->value}."));
    }

    public function reasoningMin(GenerationQuality $quality): int
    {
        return (int) ($this->reasoning[$quality->value]['min']
            ?? throw new InvalidArgumentException("No reasoning range for {$quality->value}."));
    }

    public function reasoningMax(GenerationQuality $quality): int
    {
        return (int) ($this->reasoning[$quality->value]['max']
            ?? throw new InvalidArgumentException("No reasoning range for {$quality->value}."));
    }
}
