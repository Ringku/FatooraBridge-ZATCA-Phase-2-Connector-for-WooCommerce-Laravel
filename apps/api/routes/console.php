<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('fatoora:submissions:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('fatoora:certificates:check')->dailyAt('06:00');
