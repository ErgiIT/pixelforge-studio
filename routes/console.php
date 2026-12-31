<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hourly in production: a shorter interval than the host's sleep timeout keeps the app and its
// database awake all day, which used up Neon's free monthly compute. Local has no webhooks, so it polls often.
Schedule::command('generations:reconcile')
    ->cron(app()->isLocal() ? '* * * * *' : '0 * * * *')
    ->withoutOverlapping(5);
