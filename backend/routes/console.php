<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Delete Sanctum tokens that expired more than a day ago. Needs `php artisan schedule:work` (dev) or a cron entry (prod).
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// STEP 10: recurring pickups and reminders, in the collection service timezone.
Schedule::command('ecocycle:generate-recurring-pickups')
    ->dailyAt('00:15')
    ->timezone(config('ecocycle.collection.timezone'))
    ->withoutOverlapping()
    ->onOneServer();
Schedule::command('ecocycle:send-pickup-reminders')
    ->dailyAt('18:00')
    ->timezone(config('ecocycle.collection.timezone'))
    ->withoutOverlapping();

// STEP 12: vehicle document expiry reminders (30, 14, 7, 1 days before, on the day, then weekly).
Schedule::command('ecocycle:send-vehicle-document-reminders')
    ->dailyAt('09:00')
    ->timezone(config('ecocycle.collection.timezone'))
    ->withoutOverlapping();

// STEP 13: collectors' live route positions are kept for at most 2 hours.
Schedule::command('ecocycle:prune-route-positions')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// STEP 15: bin monitoring. Fill estimates every hour (never saved as readings); due inspections daily.
Schedule::command('ecocycle:estimate-bin-fill')
    ->hourly()
    ->withoutOverlapping();
Schedule::command('ecocycle:create-bin-inspections')
    ->dailyAt('00:30')
    ->timezone(config('ecocycle.collection.timezone'))
    ->withoutOverlapping()
    ->onOneServer();

// STEP 16: smart bin alerts. Missed alerts, "no recent update" and overflow reminders every 15
// minutes (safe to run twice); the summary email of open alerts every morning.
Schedule::command('ecocycle:check-bin-alerts')
    ->everyFifteenMinutes()
    ->withoutOverlapping();
Schedule::command('ecocycle:send-bin-alert-summary')
    ->dailyAt(config('ecocycle.bin_alerts.summary_time'))
    ->timezone(config('ecocycle.collection.timezone'))
    ->withoutOverlapping()
    ->onOneServer();

// STEP 17: recycling centers reopen on their date; license expiry warnings (30 days ahead).
Schedule::command('ecocycle:reopen-recycling-centers')
    ->dailyAt('00:05')
    ->timezone(config('ecocycle.recycling_centers.timezone'))
    ->withoutOverlapping();
Schedule::command('ecocycle:check-recycling-licenses')
    ->dailyAt('08:30')
    ->timezone(config('ecocycle.recycling_centers.timezone'))
    ->withoutOverlapping();

// STEP 18: drop-offs that did not arrive expire (7 days after the planned date); reminders the day before.
Schedule::command('ecocycle:recycling-submissions')
    ->dailyAt('07:00')
    ->timezone(config('ecocycle.recycling.timezone'))
    ->withoutOverlapping();

// STEP 19: waste bank. Missing deposits and deposits waiting for a price, hourly (does nothing until
// WASTE_BANK_DEPOSITS_FROM is set); the ledger check daily (report only); approved payouts that
// were not collected expire; last month's statements on the 1st at 02:00 (Dhaka).
Schedule::command('ecocycle:waste-bank-deposits')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
Schedule::command('ecocycle:check-waste-bank')
    ->dailyAt('03:30')
    ->timezone(config('ecocycle.waste_bank.timezone'))
    ->withoutOverlapping();
Schedule::command('ecocycle:expire-waste-bank-redemptions')
    ->dailyAt('00:20')
    ->timezone(config('ecocycle.waste_bank.timezone'))
    ->withoutOverlapping();
Schedule::command('ecocycle:waste-bank-statements')
    ->monthlyOn(1, config('ecocycle.waste_bank.statements.run_at'))
    ->timezone(config('ecocycle.waste_bank.timezone'))
    ->withoutOverlapping()
    ->onOneServer();

// STEP 20: marketplace and reuse board daily jobs (expiry, verification warnings, reminders).
Schedule::command('ecocycle:marketplace-daily')
    ->dailyAt('00:40')
    ->timezone(config('ecocycle.marketplace.timezone'))
    ->withoutOverlapping()
    ->onOneServer();
