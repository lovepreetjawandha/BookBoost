<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('campaigns:send-daily')
    ->dailyAt((string) config('bookboost.campaigns.schedule_time', '00:00'))
    ->timezone((string) config('bookboost.campaigns.timezone', 'UTC'))
    ->withoutOverlapping();
