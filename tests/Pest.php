<?php

use App\Data\PricingTable;
use App\Models\Generation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * The GET /v1/pricing response from the Pixelforge docs.
 *
 * @return array<string, mixed>
 */
function pricingResponse(): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/pricing.json'), true, flags: JSON_THROW_ON_ERROR);
}

function pricingTable(): PricingTable
{
    return PricingTable::fromArray(pricingResponse());
}

/**
 * A Pixelforge generation object, as the API and webhooks send it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pixelforgeObject(Generation $generation, array $overrides = []): array
{
    return array_merge([
        'id' => $generation->provider_id ?? 'gen_test_'.$generation->id,
        'object' => 'generation',
        'status' => 'queued',
        'prompt' => $generation->prompt,
        'size' => $generation->size->value,
        'quality' => $generation->quality->value,
        'reference_images' => $generation->reference_images,
        'metadata' => ['generation_id' => (string) $generation->id, 'idempotency_key' => $generation->idempotency_key],
        'image_url' => null,
        'image_url_expires_at' => null,
        'usage' => null,
        'rates' => pricingResponse()['rates'],
        'error' => null,
        'created_at' => '2026-12-13T10:00:00Z',
        'started_at' => null,
        'completed_at' => null,
    ], $overrides);
}

/**
 * Succeeded with the docs /v1/usage example: provider cost 169,080,000, user charge 211,350,000.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function succeededObject(Generation $generation, array $overrides = []): array
{
    return pixelforgeObject($generation, array_merge([
        'status' => 'succeeded',
        'usage' => [
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
            'total_tokens' => 6291,
        ],
        'image_url' => 'https://cdn.pixelforge.test/img.png',
        'image_url_expires_at' => '2026-12-14T10:00:20Z',
        'started_at' => '2026-12-13T10:00:02Z',
        'completed_at' => '2026-12-13T10:00:20Z',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $object
 * @return array<string, mixed>
 */
function webhookEvent(array $object, ?string $eventId = null): array
{
    return [
        'id' => $eventId ?? 'evt_'.Str::random(16),
        'object' => 'event',
        'type' => 'generation.'.$object['status'],
        'created_at' => '2026-12-13T10:00:20Z',
        'data' => ['object' => $object],
    ];
}

/**
 * Posts a webhook signed like Pixelforge does: HMAC-SHA256 of "{t}.{raw body}".
 *
 * @param  array<string, mixed>  $event
 */
function postWebhook(array $event, ?int $timestamp = null, ?string $secret = null): TestResponse
{
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    $timestamp ??= time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret ?? config('services.pixelforge.webhook_secret'));

    return test()->call('POST', '/webhooks/pixelforge', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], content: $body);
}
