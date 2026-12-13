<?php

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, string>  $costs  date => cost_usd
 * @param  array<string, int>  $counts  date => generations
 */
function fakeUsage(array $costs = [], array $counts = []): void
{
    Http::fake(['*/usage*' => function ($request) use ($costs, $counts) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        $data = [];
        $day = CarbonImmutable::parse($query['start_date']);
        while ($day->toDateString() <= $query['end_date']) {
            $date = $day->toDateString();
            $data[] = ['date' => $date, 'generations' => $counts[$date] ?? 0, 'cost_usd' => $costs[$date] ?? '0.000000000'];
            $day = $day->addDay();
        }

        return Http::response(['object' => 'usage', 'data' => $data]);
    }]);
}

function billed(User $user, string $completedAt, int $providerNano, int $chargeNano, string $createdAt = '2026-12-01 00:00:00'): Generation
{
    return Generation::factory()->for($user)->create([
        'status' => GenerationStatus::Succeeded,
        'completed_at' => $completedAt,
        'provider_cost_nano' => $providerNano,
        'charge_nano' => $chargeNano,
        'created_at' => $createdAt,
    ]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'UTC'));
    config(['billing.admin_emails' => ['Boss@Example.com']]);
    $this->admin = User::factory()->create(['email' => 'boss@example.com']);
    $this->alice = User::factory()->create(['email' => 'alice@example.com']);
    $this->bob = User::factory()->create(['email' => 'bob@example.com']);
});

describe('access', function () {
    it('lets admins in, matching ADMIN_EMAILS case-insensitively', function () {
        fakeUsage();

        expect($this->admin->isAdmin())->toBeTrue();
        $this->actingAs($this->admin)->get('/admin/report')->assertOk();
    });

    it('refuses other users', function () {
        $this->actingAs($this->alice)->get('/admin/report')->assertForbidden();
    });

    it('sends guests to the login page', function () {
        $this->get('/admin/report')->assertRedirect('/login');
    });
});

it('groups by the UTC day each generation completed and matches Pixelforge to the nanodollar', function () {
    // Created on the 11th, completed just after midnight: Pixelforge bills it on the 12th.
    billed($this->alice, '2026-12-12 00:00:10', 169_080_000, 211_350_000, createdAt: '2026-12-11 23:59:50');
    billed($this->bob, '2026-12-12 10:00:00', 100, 125);
    billed($this->alice, '2026-12-10 08:00:00', 40_000, 50_000);
    Generation::factory()->for($this->alice)->create([ // failed: free, not billed
        'status' => GenerationStatus::Failed, 'completed_at' => '2026-12-12 09:00:00', 'provider_cost_nano' => 0, 'charge_nano' => 0,
    ]);
    Generation::factory()->for($this->alice)->create(['status' => GenerationStatus::Processing]);

    fakeUsage(
        costs: ['2026-12-12' => '0.169080100', '2026-12-10' => '0.000040000'],
        counts: ['2026-12-12' => 2, '2026-12-10' => 1],
    );

    $this->actingAs($this->admin)->get('/admin/report')
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Report')
            ->where('startDate', '2026-11-14') // last 30 days, today included
            ->where('endDate', '2026-12-13')
            ->has('days', 30)
            ->where('days.0.date', '2026-12-13')
            ->where('days.1.date', '2026-12-12')
            ->where('days.1.generations', 2)
            ->where('days.1.charged.exact', '$0.211350125')
            ->where('days.1.provider_cost.exact', '$0.169080100')
            ->where('days.1.profit.exact', '$0.042270025')
            ->where('days.1.pixelforge_cost.exact', '$0.169080100')
            ->where('days.1.matches', true)
            ->where('days.2.generations', 0) // the 11th: created, not completed
            ->where('days.2.matches', true)
            ->where('days.3.matches', true)
            ->where('totals.generations', 3)
            ->where('totals.matches', true)
            ->where('usageError', null)
            ->has('userDays', 3)
            ->where('userDays.0.date', '2026-12-12')
            ->where('userDays.0.user', 'alice@example.com')
            ->where('userDays.1.user', 'bob@example.com')
            ->where('userDays.2.date', '2026-12-10'));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'start_date=2026-11-14')
        && str_contains($request->url(), 'end_date=2026-12-13'));
});

it('flags a day that does not match Pixelforge', function () {
    billed($this->alice, '2026-12-12 10:00:00', 169_080_000, 211_350_000);
    fakeUsage(costs: ['2026-12-12' => '0.169080001']);

    $this->actingAs($this->admin)->get('/admin/report?start_date=2026-12-12&end_date=2026-12-12')
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 1)
            ->where('days.0.matches', false)
            ->where('totals.matches', false));
});

it('still shows our numbers when Pixelforge usage is unavailable', function () {
    billed($this->alice, '2026-12-12 10:00:00', 169_080_000, 211_350_000);
    Http::fake(['*/usage*' => fn () => throw new ConnectionException('down')]);

    $this->actingAs($this->admin)->get('/admin/report?start_date=2026-12-12&end_date=2026-12-12')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('usageError', "Couldn't reach Pixelforge for its usage numbers.")
            ->where('days.0.charged.formatted', '$0.21135')
            ->where('days.0.matches', null));
});

it('validates the date range', function (string $query, string $field) {
    $this->actingAs($this->admin)->get("/admin/report?{$query}")->assertSessionHasErrors($field);
})->with([
    'more than 92 days' => ['start_date=2026-01-01&end_date=2026-12-13', 'start_date'],
    'end before start' => ['start_date=2026-12-10&end_date=2026-12-01', 'end_date'],
    'not a date' => ['start_date=yesterday', 'start_date'],
]);
