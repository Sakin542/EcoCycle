<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A recycling submission was completed at the center (STEP 18): its records and the resident's
 * ledger rows are saved. Fired once, after the transaction commits. Step 19 (Waste Bank) listens.
 */
class RecyclingSubmissionCompleted
{
    use Dispatchable;

    public function __construct(public readonly int $submissionId) {}
}
