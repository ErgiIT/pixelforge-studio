<?php

namespace App\Actions\Reports;

use App\Data\AdminReport;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Nanodollars;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\Client\ConnectionException;

/**
 * Per UTC day: what we charged, what Pixelforge cost us, and Pixelforge's own number for that day.
 *
 * Days are grouped by the UTC date of completed_at, because Pixelforge bills a generation
 * on the day it completed, not the day it was created. Only succeeded generations cost anything.
 */
final class BuildAdminReport
{
    public function __construct(private readonly PixelforgeClient $client) {}

    public function execute(CarbonImmutable $start, CarbonImmutable $end): AdminReport
    {
        $days = [];
        foreach (CarbonPeriod::create($start, $end) as $day) {
            $date = $day->toDateString();
            $days[$date] = [
                'date' => $date,
                'generations' => 0,
                'charged_nano' => 0,
                'provider_nano' => 0,
                'pixelforge_generations' => null,
                'pixelforge_cost_nano' => null,
            ];
        }

        $userDays = [];

        $billed = Generation::query()
            ->with('user:id,name,email')
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $start->startOfDay())
            ->where('completed_at', '<', $end->addDay()->startOfDay())
            ->select(['id', 'user_id', 'completed_at', 'charge_nano', 'provider_cost_nano'])
            ->lazyById();

        foreach ($billed as $generation) {
            $date = $generation->completed_at->utc()->toDateString();

            $days[$date]['generations']++;
            $days[$date]['charged_nano'] += $generation->charge_nano;
            $days[$date]['provider_nano'] += $generation->provider_cost_nano;

            $key = $date.'|'.$generation->user_id;
            $userDays[$key] ??= [
                'date' => $date,
                'user_id' => $generation->user_id,
                'user' => $generation->user?->email ?? 'Deleted user',
                'generations' => 0,
                'charged_nano' => 0,
                'provider_nano' => 0,
            ];
            $userDays[$key]['generations']++;
            $userDays[$key]['charged_nano'] += $generation->charge_nano;
            $userDays[$key]['provider_nano'] += $generation->provider_cost_nano;
        }

        $usageError = $this->addPixelforgeUsage($days, $start, $end);

        $userDays = array_values($userDays);
        usort($userDays, fn (array $a, array $b): int => [$b['date'], $b['charged_nano']] <=> [$a['date'], $a['charged_nano']]);

        return new AdminReport(
            startDate: $start->toDateString(),
            endDate: $end->toDateString(),
            days: array_reverse(array_values($days)),
            userDays: $userDays,
            usageError: $usageError,
        );
    }

    /**
     * Pixelforge reports usage per API key, so this matches only for the key this environment uses.
     *
     * @param  array<string, array<string, mixed>>  $days
     * @return string|null An error to show, or null when Pixelforge's numbers were added.
     */
    private function addPixelforgeUsage(array &$days, CarbonImmutable $start, CarbonImmutable $end): ?string
    {
        try {
            $response = $this->client->usage($start->toDateString(), $end->toDateString());
        } catch (ConnectionException) {
            return "Couldn't reach Pixelforge for its usage numbers.";
        }

        if (! $response->successful()) {
            return 'Pixelforge usage unavailable: '.($response->json('error.message') ?? 'HTTP '.$response->status());
        }

        foreach ($days as $date => $_) {
            $days[$date]['pixelforge_generations'] = 0;
            $days[$date]['pixelforge_cost_nano'] = 0;
        }

        foreach ((array) $response->json('data') as $row) {
            if (isset($days[$row['date']])) {
                $days[$row['date']]['pixelforge_generations'] = (int) $row['generations'];
                $days[$row['date']]['pixelforge_cost_nano'] = Nanodollars::fromUsd((string) $row['cost_usd']);
            }
        }

        return null;
    }
}
