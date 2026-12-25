<?php

namespace App\Jobs\WasteBank;

use App\Models\WasteBank;
use App\Services\WasteBank\StatementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** STEP 19: makes one account's statement for one month (default queue). Running twice makes no second file. */
class GenerateStatementJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly int $bankId, public readonly string $month) {}

    public function uniqueId(): string
    {
        return "{$this->bankId}:{$this->month}";
    }

    public function handle(StatementService $statements): void
    {
        ini_set('memory_limit', '512M');
        $statements->generate(WasteBank::query()->findOrFail($this->bankId), $this->month);
    }
}
