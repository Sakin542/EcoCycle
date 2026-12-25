<?php

namespace App\Services\WasteBank;

use App\Models\RecyclingCenter;
use App\Models\WasteBank;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankStatement;
use App\Models\WasteBankTransaction;
use App\Services\LiveRecords;
use Closure;

/**
 * STEP 19: real-time waste bank pages. Every saved account, ledger entry, deposit, correction,
 * payout and statement sends `record.changed` (topic waste-bank, { topic, id } only) to the
 * admins' live.waste-bank channel and to the owner's users.{id}; a cash payout also to the
 * manager of its center. Pages fetch again through the API, so no amount travels on the socket.
 */
final class WasteBankLive
{
    /** @param Closure(): LiveRecords $live */
    public static function register(Closure $live): void
    {
        $owner = static fn (?int $bankId) => $bankId ? WasteBank::query()->whereKey($bankId)->value('user_id') : null;
        $touch = static fn (int $bankId, array $extra = []) => $live()->touched('waste-bank', $bankId, [$owner($bankId), ...$extra]);

        WasteBank::saved(fn (WasteBank $b) => $live()->touched('waste-bank', $b->id, [$b->user_id]));
        WasteBankTransaction::created(fn (WasteBankTransaction $t) => $touch((int) $t->waste_bank_id));
        WasteBankDeposit::saved(fn (WasteBankDeposit $d) => $touch((int) $d->waste_bank_id));
        WasteBankCorrection::saved(fn (WasteBankCorrection $c) => $touch((int) WasteBankDeposit::query()->whereKey($c->waste_bank_deposit_id)->value('waste_bank_id')));
        WasteBankRedemption::saved(fn (WasteBankRedemption $r) => $touch((int) $r->waste_bank_id,
            $r->recycling_center_id ? [RecyclingCenter::withTrashed()->whereKey($r->recycling_center_id)->value('manager_id')] : []));
        WasteBankStatement::saved(fn (WasteBankStatement $s) => $touch((int) $s->waste_bank_id));
    }
}
