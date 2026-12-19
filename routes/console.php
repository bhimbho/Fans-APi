<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Claim due profiles and queue their refreshes. withoutOverlapping stops two
// scheduler runs from walking the table at the same time.
Schedule::command('profiles:dispatch-due')->everyMinute()->withoutOverlapping();
