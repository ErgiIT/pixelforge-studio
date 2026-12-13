<?php

use App\Actions\Pricing\CalculateGenerationCost;
use App\Data\Rates;
use App\Data\TokenUsage;

$defaultRates = fn (): Rates => Rates::fromArray([
    'input_text_tokens' => '5.00',
    'input_image_tokens' => '10.00',
    'output_tokens' => '40.00',
    'reasoning_tokens' => '12.50',
]);

it('matches the docs worked example to the nanodollar', function () use ($defaultRates) {
    // high, 1536x1024, 400-char prompt, 2 reference images, maximum reasoning
    $usage = new TokenUsage(inputText: 115, inputImage: 1_530, output: 6_450, reasoning: 8_000);

    expect((new CalculateGenerationCost)->execute($usage, $defaultRates()))
        ->toBe(373_875_000); // "0.373875000"
});

it('matches the docs /v1/usage example', function () use ($defaultRates) {
    $usage = new TokenUsage(inputText: 41, inputImage: 0, output: 3_300, reasoning: 2_950);

    expect((new CalculateGenerationCost)->execute($usage, $defaultRates()))
        ->toBe(169_080_000); // "0.169080000"
});

it('uses the rates it is given, not the current price list', function () {
    $oldRates = Rates::fromArray([
        'input_text_tokens' => '2.50',
        'input_image_tokens' => '8.00',
        'output_tokens' => '30.00',
        'reasoning_tokens' => '10.00',
    ]);

    $usage = new TokenUsage(inputText: 10, inputImage: 765, output: 1_100, reasoning: 500);

    // 10×2500 + 765×8000 + 1100×30000 + 500×10000
    expect((new CalculateGenerationCost)->execute($usage, $oldRates))->toBe(44_145_000);
});

it('rounds up to a whole nanodollar if a rate ever has more than 3 decimals', function () {
    $tinyRates = Rates::fromArray([
        'input_text_tokens' => '0.0001', // 0.1 nanodollar per token
        'input_image_tokens' => '0',
        'output_tokens' => '0',
        'reasoning_tokens' => '0',
    ]);

    $usage = new TokenUsage(inputText: 15, inputImage: 0, output: 0, reasoning: 0);

    expect((new CalculateGenerationCost)->execute($usage, $tinyRates))->toBe(2); // 1.5 -> 2
});

it('costs nothing for zero tokens', function () use ($defaultRates) {
    expect((new CalculateGenerationCost)->execute(new TokenUsage(0, 0, 0, 0), $defaultRates()))->toBe(0);
});

it('reads Pixelforge usage objects', function () {
    $usage = TokenUsage::fromArray([
        'input_text_tokens' => 12,
        'input_image_tokens' => 765,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 3_184,
        'total_tokens' => 10_411,
    ]);

    expect($usage->toArray())->toBe([
        'input_text_tokens' => 12,
        'input_image_tokens' => 765,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 3_184,
    ]);
});

it('refuses usage with a missing token type', function () {
    TokenUsage::fromArray(['input_text_tokens' => 1, 'output_tokens' => 1, 'reasoning_tokens' => 1]);
})->throws(InvalidArgumentException::class);

it('refuses float rates because they have already lost precision', function () {
    Rates::fromArray([
        'input_text_tokens' => 5.0,
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ]);
})->throws(InvalidArgumentException::class);
