<?php

namespace App\Data;

use App\Enums\TokenType;
use InvalidArgumentException;

/**
 * USD per 1M tokens, kept as decimal strings ("12.50") so no float ever touches money.
 */
final readonly class Rates
{
    /**
     * @param  array<string, string>  $perMillion  Keyed by TokenType value.
     */
    private function __construct(private array $perMillion) {}

    /**
     * @param  array<string, mixed>  $rates  Pixelforge's `rates` object.
     */
    public static function fromArray(array $rates): self
    {
        $perMillion = [];

        foreach (TokenType::cases() as $type) {
            $value = $rates[$type->value] ?? null;

            // Strings (or ints) only: a float here would already have lost precision.
            if (! (is_string($value) || is_int($value)) || ! preg_match('/^\d+(\.\d+)?$/', (string) $value)) {
                throw new InvalidArgumentException("Rate [{$type->value}] must be a decimal string.");
            }

            $perMillion[$type->value] = (string) $value;
        }

        return new self($perMillion);
    }

    public function get(TokenType $type): string
    {
        return $this->perMillion[$type->value];
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->perMillion;
    }
}
