<?php

namespace App\Services\Pixelforge;

use App\Models\Generation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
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

    /**
     * POST /v1/generations. Returns the raw response: the caller decides what each status means.
     * The body is built only from stored fields, so a retry with the same Idempotency-Key
     * sends identical parameters and gets the same generation back (never a 409).
     *
     * @throws ConnectionException on timeout or network failure.
     */
    public function createGeneration(Generation $generation): Response
    {
        $payload = [
            'prompt' => $generation->prompt,
            'size' => $generation->size->value,
            'quality' => $generation->quality->value,
            'metadata' => [
                'generation_id' => (string) $generation->id,
                // Ids restart at 1 in every environment (local, staging, production) on the same
                // Pixelforge account; the idempotency key is a UUID, so it tells them apart.
                'idempotency_key' => $generation->idempotency_key,
            ],
        ];

        if ($generation->reference_images !== []) {
            $payload['reference_images'] = $generation->reference_images;
        }

        return $this->request()
            ->withHeaders(['Idempotency-Key' => $generation->idempotency_key])
            ->post('generations', $payload);
    }

    /**
     * GET /v1/generations/{id}.
     *
     * @throws ConnectionException
     */
    public function getGeneration(string $providerId): Response
    {
        return $this->request()->get('generations/'.rawurlencode($providerId));
    }

    /**
     * GET /v1/generations: newest first, cursor pagination (limit 1–100).
     *
     * @throws ConnectionException
     */
    public function listGenerations(?string $cursor = null, int $limit = 100): Response
    {
        return $this->request()->get('generations', array_filter([
            'limit' => $limit,
            'cursor' => $cursor,
        ]));
    }

    /**
     * GET /v1/usage for this API key only, by UTC completion day (max 92 days).
     *
     * @throws ConnectionException
     */
    public function usage(string $startDate, string $endDate): Response
    {
        return $this->request()->get('usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);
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
