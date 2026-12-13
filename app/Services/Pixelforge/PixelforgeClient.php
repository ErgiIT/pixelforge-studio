<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP wrapper. Only builds requests; decisions about retries live in the jobs.
 */
final class PixelforgeClient
{
    /**
     * GET /v1/pricing (no auth needed).
     *
     * @return array<string, mixed>
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function pricing(): array
    {
        return $this->request()->get('pricing')->throw()->json();
    }

    private function request(): PendingRequest
    {
        $request = Http::baseUrl((string) config('services.pixelforge.base_url'))
            ->acceptJson()
            ->timeout((int) config('services.pixelforge.timeout'));

        $apiKey = config('services.pixelforge.api_key');

        return is_string($apiKey) && $apiKey !== '' ? $request->withToken($apiKey) : $request;
    }
}
