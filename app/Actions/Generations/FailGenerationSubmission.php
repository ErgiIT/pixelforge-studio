<?php

namespace App\Actions\Generations;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use Illuminate\Support\Facades\DB;

/**
 * Marks a generation failed when Pixelforge refused it, or we gave up sending it.
 * Free: no charge row is ever written for it.
 */
final class FailGenerationSubmission
{
    /** Our own code for "we never got a 202". A later Pixelforge event may override it. */
    public const ERROR_CODE = 'submit_failed';

    public function execute(Generation $generation, string $errorCode, string $message): void
    {
        DB::transaction(function () use ($generation, $errorCode, $message): void {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            // Pixelforge accepted it after all (a webhook got here first): it's no longer ours to fail.
            if ($locked->provider_id !== null || $locked->status !== GenerationStatus::Queued) {
                return;
            }

            $locked->update([
                'status' => GenerationStatus::Failed,
                'error_code' => $errorCode,
                'error_message' => $message,
                'provider_cost_nano' => 0,
                'charge_nano' => 0,
                'completed_at' => now(),
            ]);
        });
    }
}
