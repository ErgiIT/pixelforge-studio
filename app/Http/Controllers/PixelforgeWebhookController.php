<?php

namespace App\Http\Controllers;

use App\Actions\Webhooks\HandlePixelforgeWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PixelforgeWebhookController extends Controller
{
    /**
     * Signature already checked by VerifyPixelforgeSignature. Only quick DB work happens here,
     * well inside Pixelforge's 10-second limit.
     */
    public function __invoke(Request $request, HandlePixelforgeWebhook $handleWebhook): Response
    {
        $handleWebhook->execute($request->json()->all());

        return response()->noContent();
    }
}
