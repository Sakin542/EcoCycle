<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Delete Sanctum tokens that expired more than a day ago. Needs `php artisan schedule:work` (dev) or a cron entry (prod).
Schedule::command('sanctum:prune-expired --hours=24')->daily();
