<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pixelforge-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "{t}.{raw body}">
 * Checked on the raw body, before any JSON decoding, as the docs require.
 */
class VerifyPixelforgeSignature
{
    public const TOLERANCE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.pixelforge.webhook_secret');

        if ($secret === '' || ! $this->isValid($request, $secret)) {
            return response()->json(['error' => 'Invalid signature.'], 400);
        }

        return $next($request);
    }

    private function isValid(Request $request, string $secret): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', (string) $request->header('Pixelforge-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            match ($key) {
                't' => $timestamp = $value,
                'v1' => $signatures[] = $value,
                default => null,
            };
        }

        // Old timestamps are rejected so a captured request can't be replayed later.
        if (! ctype_digit((string) $timestamp) || abs(time() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
