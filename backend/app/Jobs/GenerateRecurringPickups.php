<?php

namespace App\Jobs;

use App\Services\RecurringPickupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

/**
 * Generates the due occurrences of one recurring pickup schedule (STEP 10). Idempotent:
 * RecurringPickupService claims each occurrence in a unique row before creating a request.
 */
class GenerateRecurringPickups implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $scheduleId, public readonly string $today) {}

    public function uniqueId(): string
    {
        return "{$this->scheduleId}:{$this->today}";
    }

    public function handle(RecurringPickupService $recurring): void
    {
        $recurring->generateFor($this->scheduleId, Carbon::parse($this->today, config('ecocycle.collection.timezone')));
    }
}
