<?php

namespace App\Jobs\WasteBank;

use App\Services\WasteBank\DepositService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * STEP 19: creates the waste bank deposit of a completed submission (default queue). Safe to run
 * twice, in two workers at once, or after the hourly catch-up already made it: one deposit only.
 */
class CreateDepositJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $submissionId) {}

    public function handle(DepositService $deposits): void
    {
        $deposits->createFor($this->submissionId);
    }

    public function backoff(): array
    {
        return [30, 120];
    }
}
