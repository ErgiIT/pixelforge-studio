<?php

namespace App\Data;

use App\Enums\TokenType;
use InvalidArgumentException;

final readonly class TokenUsage
{
    public function __construct(
        public int $inputText,
        public int $inputImage,
        public int $output,
        public int $reasoning,
    ) {}

    /**
     * @param  array<string, mixed>  $usage  Pixelforge's `usage` object.
     */
    public static function fromArray(array $usage): self
    {
        $tokens = [];

        foreach (TokenType::cases() as $type) {
            $value = $usage[$type->value] ?? null;

            if (! is_int($value) || $value < 0) {
                throw new InvalidArgumentException("Usage field [{$type->value}] must be a non-negative integer.");
            }

            $tokens[] = $value;
        }

        return new self(...$tokens);
    }

    public function get(TokenType $type): int
    {
        return match ($type) {
            TokenType::InputText => $this->inputText,
            TokenType::InputImage => $this->inputImage,
            TokenType::Output => $this->output,
            TokenType::Reasoning => $this->reasoning,
        };
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        $tokens = [];

        foreach (TokenType::cases() as $type) {
            $tokens[$type->value] = $this->get($type);
        }

        return $tokens;
    }
}
