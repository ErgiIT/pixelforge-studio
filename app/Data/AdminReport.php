<?php

namespace App\Data;

use App\Support\Nanodollars;

/**
 * Amounts are integer nanodollars until toArray() turns them into display strings.
 *
 * @phpstan-type DayRow array{date: string, generations: int, charged_nano: int, provider_nano: int, pixelforge_generations: int|null, pixelforge_cost_nano: int|null}
 * @phpstan-type UserDayRow array{date: string, user_id: int|null, user: string, generations: int, charged_nano: int, provider_nano: int}
 */
final readonly class AdminReport
{
    /**
     * @param  list<DayRow>  $days  Newest first, every day of the range.
     * @param  list<UserDayRow>  $userDays  Only days where the user had billed generations.
     */
    public function __construct(
        public string $startDate,
        public string $endDate,
        public array $days,
        public array $userDays,
        public ?string $usageError,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $sum = fn (string $key, array $rows): int => array_sum(array_column($rows, $key));

        $totals = [
            'generations' => $sum('generations', $this->days),
            'charged_nano' => $sum('charged_nano', $this->days),
            'provider_nano' => $sum('provider_nano', $this->days),
            'pixelforge_generations' => $this->usageError === null ? $sum('pixelforge_generations', $this->days) : null,
            'pixelforge_cost_nano' => $this->usageError === null ? $sum('pixelforge_cost_nano', $this->days) : null,
        ];

        return [
            'startDate' => $this->startDate,
            'endDate' => $this->endDate,
            'usageError' => $this->usageError,
            'days' => array_map(fn (array $row): array => $this->present($row), $this->days),
            'totals' => $this->present($totals),
            'userDays' => array_map(fn (array $row): array => $this->present($row), $this->userDays),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $presented = [
            ...$row,
            'charged' => Nanodollars::forDisplay($row['charged_nano']),
            'provider_cost' => Nanodollars::forDisplay($row['provider_nano']),
            'profit' => Nanodollars::forDisplay($row['charged_nano'] - $row['provider_nano']),
        ];

        if (array_key_exists('pixelforge_cost_nano', $row)) {
            $presented['pixelforge_cost'] = Nanodollars::forDisplay($row['pixelforge_cost_nano']);
            // Compared as integers: an exact match to the nanodollar, or not.
            $presented['matches'] = $row['pixelforge_cost_nano'] === null ? null : $row['pixelforge_cost_nano'] === $row['provider_nano'];
        }

        unset($presented['charged_nano'], $presented['provider_nano'], $presented['pixelforge_cost_nano']);

        return $presented;
    }
}
