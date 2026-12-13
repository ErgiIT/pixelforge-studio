<?php

use App\Actions\Pricing\ApplyMarkup;

it('adds 25% to the provider cost', function (int $providerCost, int $charge) {
    expect((new ApplyMarkup)->execute($providerCost))->toBe($charge);
})->with([
    'docs worked example' => [373_875_000, 467_343_750],
    'docs usage example' => [169_080_000, 211_350_000],
    'divisible by 4' => [4, 5],
    'zero' => [0, 0],
]);

it('rounds the markup up, never down', function (int $providerCost, int $charge) {
    expect((new ApplyMarkup)->execute($providerCost))->toBe($charge);
})->with([
    '1 × 1.25 = 1.25' => [1, 2],
    '3 × 1.25 = 3.75' => [3, 4],
    '46_125_001 × 1.25 = 57_656_251.25' => [46_125_001, 57_656_252],
]);

it('reads the markup from config', function () {
    config(['billing.markup_percent' => 10]);

    expect((new ApplyMarkup)->execute(7))->toBe(8); // 7.7 -> 8
});
