<?php

namespace App\Actions\Pricing;

use App\Data\PricingTable;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pixelforge's price list, cached for 5 minutes. If Pixelforge is down we fall back to
 * the last good copy: it only feeds estimates, real charges use each generation's rates.
 */
final class GetPricingTable
{
    public const CACHE_KEY = 'pixelforge.pricing';

    public const LAST_KNOWN_KEY = 'pixelforge.pricing.last_known';

    public function __construct(private readonly PixelforgeClient $client) {}

    /**
     * @throws ConnectionException|RequestException when Pixelforge is down and nothing was cached before.
     */
    public function execute(): PricingTable
    {
        $raw = Cache::remember(
            self::CACHE_KEY,
            (int) config('services.pixelforge.pricing_cache_seconds'),
            fn (): array => $this->fetch(),
        );

        return PricingTable::fromArray($raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(): array
    {
        try {
            $raw = $this->client->pricing();
        } catch (ConnectionException|RequestException $e) {
            $lastKnown = Cache::get(self::LAST_KNOWN_KEY);

            if (! is_array($lastKnown)) {
                throw $e;
            }

            Log::warning('Pixelforge pricing unavailable, using last known prices.', ['error' => $e->getMessage()]);

            return $lastKnown;
        }

        PricingTable::fromArray($raw); // never cache a response we can't parse
        Cache::forever(self::LAST_KNOWN_KEY, $raw);

        return $raw;
    }
}
