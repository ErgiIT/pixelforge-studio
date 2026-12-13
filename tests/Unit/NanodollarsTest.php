<?php

use App\Support\Nanodollars;
use Brick\Math\Exception\RoundingNecessaryException;

it('formats amounts with 2 to 9 decimals', function (int $nano, string $formatted) {
    expect(Nanodollars::format($nano))->toBe($formatted);
})->with([
    [46_125_000, '$0.046125'],
    [0, '$0.00'],
    [1_000_000_000, '$1.00'],
    [1_500_000_000, '$1.50'],
    [1, '$0.000000001'],
    [12_345_678_901, '$12.345678901'],
    [-50_000_000, '-$0.05'],
]);

it('converts Pixelforge USD strings to nanodollars and back', function () {
    expect(Nanodollars::fromUsd('0.373875000'))->toBe(373_875_000)
        ->and(Nanodollars::fromUsd('20'))->toBe(20_000_000_000)
        ->and(Nanodollars::toUsd(169_080_000))->toBe('0.169080000')
        ->and(Nanodollars::toUsd(0))->toBe('0.000000000');
});

it('refuses amounts smaller than a nanodollar instead of rounding them', function () {
    Nanodollars::fromUsd('0.0000000001');
})->throws(RoundingNecessaryException::class);
