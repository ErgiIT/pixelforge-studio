<?php

use App\Actions\Pricing\EstimateGenerationCost;
use App\Data\GenerationEstimate;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;

function estimate(string $prompt, GenerationQuality $quality, GenerationSize $size, int $images = 0): GenerationEstimate
{
    return app(EstimateGenerationCost::class)->execute(pricingTable(), $prompt, $quality, $size, $images);
}

it('gives the docs maximum for a high 1536x1024 image with 2 references', function () {
    $estimate = estimate(str_repeat('a', 400), GenerationQuality::High, GenerationSize::Landscape, images: 2);

    expect($estimate->maxTokens->toArray())->toBe([
        'input_text_tokens' => 115,
        'input_image_tokens' => 1_530,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 8_000,
    ])
        ->and($estimate->maxProviderNano)->toBe(373_875_000)
        ->and($estimate->maxChargeNano)->toBe(467_343_750);

    expect($estimate->expectedTokens->toArray())->toBe([
        'input_text_tokens' => 100,
        'input_image_tokens' => 1_530,
        'output_tokens' => 6_450,
        'reasoning_tokens' => 4_500, // midpoint of 1,000–8,000
    ])
        ->and($estimate->expectedProviderNano)->toBe(330_050_000)
        ->and($estimate->expectedChargeNano)->toBe(412_562_500);
});

it('estimates a short low-quality prompt', function () {
    $estimate = estimate('Hello world', GenerationQuality::Low, GenerationSize::Square);

    // 11 chars -> 3 tokens expected, ceil(3 × 1.15) = 4 max
    expect($estimate->expectedTokens->toArray())->toBe([
        'input_text_tokens' => 3,
        'input_image_tokens' => 0,
        'output_tokens' => 280,
        'reasoning_tokens' => 250,
    ])
        ->and($estimate->maxTokens->inputText)->toBe(4)
        ->and($estimate->maxTokens->reasoning)->toBe(500)
        ->and($estimate->expectedChargeNano)->toBe(17_925_000)  // $0.017925
        ->and($estimate->maxChargeNano)->toBe(21_837_500);      // $0.0218375
});

it('counts Unicode characters, not bytes', function () {
    $estimate = estimate(str_repeat('é', 10), GenerationQuality::Medium, GenerationSize::Portrait);

    expect($estimate->expectedTokens->inputText)->toBe(3) // 10 chars, not 20 bytes
        ->and($estimate->expectedTokens->output)->toBe(1_650)
        ->and($estimate->expectedTokens->reasoning)->toBe(1_100);
});

it('never estimates the maximum below the expected cost', function (GenerationQuality $quality, GenerationSize $size) {
    $estimate = estimate(str_repeat('word ', 300), $quality, $size, images: 1);

    expect($estimate->maxChargeNano)->toBeGreaterThanOrEqual($estimate->expectedChargeNano);
})->with(GenerationQuality::cases())->with(GenerationSize::cases());
