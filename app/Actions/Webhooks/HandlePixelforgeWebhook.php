<?php

namespace App\Actions\Webhooks;

use App\Actions\Generations\ApplyGenerationState;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records a verified event once, then applies its generation object.
 * Both happen in one transaction: if applying throws, the event row is rolled back too,
 * so Pixelforge's retry is processed again instead of being skipped as a duplicate.
 */
final class HandlePixelforgeWebhook
{
    public function __construct(private readonly ApplyGenerationState $applyState) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function execute(array $event): void
    {
        if (($event['type'] ?? null) === 'ping') {
            return;
        }

        $object = $event['data']['object'] ?? null;

        if (! is_array($object) || ! isset($event['id'], $object['id'])) {
            Log::warning('Pixelforge webhook without an event id or generation object.', ['event' => $event]);

            return;
        }

        DB::transaction(function () use ($event, $object): void {
            // The unique index on event_id is the dedupe: 0 rows inserted = we've seen it.
            $inserted = WebhookEvent::query()->insertOrIgnore([
                'event_id' => $event['id'],
                'type' => (string) ($event['type'] ?? ''),
                'provider_generation_id' => $object['id'],
                'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return;
            }

            $generation = $this->findGeneration($object);

            if ($generation === null) {
                // e.g. an event for another environment's key. Nothing of ours to update.
                Log::info('Pixelforge webhook for an unknown generation.', ['provider_id' => $object['id']]);

                return;
            }

            $this->applyState->execute($generation, $object);
        });
    }

    /**
     * By provider_id, or else by our own id in metadata: the webhook can arrive
     * before the POST response, i.e. before we've saved provider_id.
     *
     * @param  array<string, mixed>  $object
     */
    private function findGeneration(array $object): ?Generation
    {
        $generation = Generation::query()->where('provider_id', $object['id'])->first();

        if ($generation !== null) {
            return $generation;
        }

        $localId = $object['metadata']['generation_id'] ?? null;

        if (! is_string($localId) || ! ctype_digit($localId)) {
            return null;
        }

        // Only a generation that has no provider_id yet can be claimed this way.
        return Generation::query()->whereKey((int) $localId)->whereNull('provider_id')->first();
    }
}
