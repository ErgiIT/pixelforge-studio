<?php

use App\Actions\Pricing\GetPricingTable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('fetches pricing once and caches it', function () {
    Http::fake(['*/pricing' => Http::response(pricingResponse())]);

    $first = app(GetPricingTable::class)->execute();
    app(GetPricingTable::class)->execute();

    Http::assertSentCount(1);
    expect($first->rates->toArray()['reasoning_tokens'])->toBe('12.50');
});

it('falls back to the last known prices when Pixelforge is down', function () {
    Http::fake(['*/pricing' => Http::sequence()
        ->push(pricingResponse())
        ->push(['error' => ['code' => 'overloaded']], 503)]);

    app(GetPricingTable::class)->execute();
    Cache::forget(GetPricingTable::CACHE_KEY); // the 5-minute cache expires

    $table = app(GetPricingTable::class)->execute();

    Http::assertSentCount(2);
    expect($table->tokensPerReferenceImage)->toBe(765);
});

it('throws when Pixelforge is down and nothing was ever cached', function () {
    Http::fake(['*/pricing' => fn () => throw new ConnectionException('timeout')]);

    app(GetPricingTable::class)->execute();
})->throws(ConnectionException::class);
