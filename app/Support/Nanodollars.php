<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Money is stored as integer nanodollars ($1 = 1,000,000,000).
 * Pixelforge reports USD with exactly 9 decimals, so this is lossless.
 */
final class Nanodollars
{
    public const PER_DOLLAR = 1_000_000_000;

    /**
     * "0.373875000" -> 373875000. Throws if the string has more than 9 decimals.
     */
    public static function fromUsd(string $usd): int
    {
        return BigDecimal::of($usd)
            ->multipliedBy(self::PER_DOLLAR)
            ->toScale(0, RoundingMode::UNNECESSARY)
            ->toInt();
    }

    /**
     * 373875000 -> "0.373875000" (exact, 9 decimals, the same form as Pixelforge's cost_usd).
     */
    public static function toUsd(int $nano): string
    {
        return (string) BigDecimal::ofUnscaledValue($nano, 9);
    }

    /**
     * For Inertia props. The frontend only shows these strings; it never calculates with them.
     *
     * @return array{nano: string, formatted: string, exact: string}|null
     */
    public static function forDisplay(?int $nano): ?array
    {
        if ($nano === null) {
            return null;
        }

        return [
            'nano' => (string) $nano,
            'formatted' => self::format($nano),
            'exact' => '$'.self::toUsd($nano),
        ];
    }

    /**
     * 46125000 -> "$0.046125". At least 2 decimals, at most 9, trailing zeros trimmed.
     */
    public static function format(int $nano): string
    {
        $sign = $nano < 0 ? '-' : '';
        [$whole, $fraction] = explode('.', self::toUsd(abs($nano)));
        $fraction = str_pad(rtrim($fraction, '0'), 2, '0');

        return "{$sign}\${$whole}.{$fraction}";
    }
}
