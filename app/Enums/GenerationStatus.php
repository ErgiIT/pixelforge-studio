<?php

namespace App\Enums;

enum GenerationStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * Statuses only move to a higher rank. Webhooks arrive out of order,
     * so a lower-ranked update must never overwrite a higher one.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Queued => 0,
            self::Processing => 1,
            self::Succeeded, self::Failed => 2,
        };
    }

    public function isFinal(): bool
    {
        return $this->rank() === 2;
    }

    /**
     * @return list<self>
     */
    public static function unfinished(): array
    {
        return [self::Queued, self::Processing];
    }
}
