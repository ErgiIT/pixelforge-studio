<?php

namespace App\Http\Resources;

use App\Actions\Generations\FailGenerationSubmission;
use App\Models\Generation;
use App\Support\Nanodollars;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Generation
 */
class GenerationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $imageExpired = $this->image_url !== null
            && $this->image_url_expires_at !== null
            && $this->image_url_expires_at->isPast();

        return [
            'id' => $this->id,
            'prompt' => $this->prompt,
            'size' => $this->size->value,
            'quality' => $this->quality->value,
            'reference_image_count' => count($this->reference_images),
            'status' => $this->status->value,
            'is_final' => $this->isFinal(),
            'image_url' => $imageExpired ? null : $this->image_url,
            'image_expired' => $imageExpired,
            'estimated' => Nanodollars::forDisplay($this->estimated_nano),
            'max' => Nanodollars::forDisplay($this->max_nano),
            'charged' => Nanodollars::forDisplay($this->charge_nano),
            'error' => $this->error_code === null ? null : $this->errorForHumans(),
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }

    private function errorForHumans(): string
    {
        return match ($this->error_code) {
            'generation_failed' => "Pixelforge couldn't create an image for this prompt.",
            'internal_error' => 'Pixelforge had an internal error. Trying again usually works.',
            FailGenerationSubmission::ERROR_CODE => 'Pixelforge was too busy to accept this generation.',
            default => $this->error_message ?? 'Something went wrong.',
        };
    }
}
