<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:cleanup-activity-log --force')->daily();
Schedule::command('app:check-updates')->twiceDaily(6, 18);
// Not on the full five minutes, when most feedings are planned.
Schedule::command('app:restore-skipped-feedings')->cron('2-59/5 * * * *');
