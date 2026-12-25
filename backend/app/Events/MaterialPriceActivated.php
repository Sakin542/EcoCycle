<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * STEP 19: a material price became active (added, approved or imported). Deposits waiting for a
 * price (pending_price) are calculated again. Fired after the transaction commits.
 */
class MaterialPriceActivated
{
    use Dispatchable;

    public function __construct(public readonly int $materialPriceId) {}
}
