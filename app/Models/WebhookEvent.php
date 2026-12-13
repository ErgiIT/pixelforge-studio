<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per Pixelforge event id. The unique index on event_id is the dedupe.
 *
 * @property int $id
 * @property string $event_id
 * @property string $type
 * @property string|null $provider_generation_id
 * @property array<string, mixed> $payload
 */
class WebhookEvent extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'type',
        'provider_generation_id',
        'payload',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
