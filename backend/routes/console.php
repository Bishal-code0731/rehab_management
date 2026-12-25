<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automatic In-house -> Out-house upgrade when a programme completes (also runs whenever patient pages load).
Schedule::command('patients:process-upgrades')->dailyAt('00:15');
