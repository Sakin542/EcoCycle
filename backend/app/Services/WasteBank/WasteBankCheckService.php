<?php

namespace App\Services\WasteBank;

use App\Enums\CorrectionStatus;
use App\Enums\DepositStatus;
use App\Enums\LedgerDirection;
use App\Enums\RewardType;
use App\Models\Reward;
use App\Models\WasteBank;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankTransaction;
use App\Services\WasteBankService;
use App\Support\Money;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19: `php artisan ecocycle:check-waste-bank` (daily). Compares every cached balance, hold
 * and total with the ledger, every balance_after with the running sum, every credited deposit
 * with its ledger entry, and points with deposits. It only reports (to admins and the admin
 * page); it never repairs anything by itself.
 */
class WasteBankCheckService
{
    public const CACHE_KEY = 'waste-bank:check-report';

    public function __construct(private readonly WasteBankService $banks) {}

    /** @return array{checked_at: string, accounts: int, deposits: int, problems: list<string>} */
    public function run(): array
    {
        $problems = [];
        $accounts = 0;
        WasteBank::query()->orderBy('id')->chunkById(200, function ($banks) use (&$problems, &$accounts) {
            foreach ($banks as $bank) {
                $accounts++;
                array_push($problems, ...$this->account($bank));
            }
        });
        $deposits = 0;
        WasteBankDeposit::query()->orderBy('id')->chunkById(200, function ($rows) use (&$problems, &$deposits) {
            foreach ($rows as $d) {
                $deposits++;
                array_push($problems, ...$this->deposit($d));
            }
        });
        $report = ['checked_at' => now()->toIso8601String(), 'accounts' => $accounts, 'deposits' => $deposits, 'problems' => $problems];
        cache()->forever(self::CACHE_KEY, $report);

        return $report;
    }

    /** @return list<string> */
    private function account(WasteBank $bank): array
    {
        $out = [];
        $code = $bank->account_code ?? "account {$bank->id}";
        $running = '0.00';
        $deposited = '0.00';
        $redeemed = '0.00';
        $rows = WasteBankTransaction::query()->where('waste_bank_id', $bank->id)->with('reversed')->orderBy('id')->get();
        foreach ($rows as $t) {
            $running = $t->direction === LedgerDirection::Credit ? Money::add($running, (string) $t->amount) : Money::sub($running, (string) $t->amount);
            if (Money::cmp($running, (string) $t->balance_after) !== 0) {
                $out[] = "{$code}: entry {$t->id} says balance after {$t->balance_after}, the entries add up to {$running}.";
                $running = (string) $t->balance_after; // report each break once
            }
            [$dep, $red] = $this->banks->totalsEffect($t, $t->reversed);
            $deposited = Money::add($deposited, $dep);
            $redeemed = Money::add($redeemed, $red);
        }
        $sum = $rows->reduce(fn (string $s, $t) => $t->direction === LedgerDirection::Credit ? Money::add($s, (string) $t->amount) : Money::sub($s, (string) $t->amount), '0.00');
        if (Money::cmp($sum, (string) $bank->current_balance) !== 0) {
            $out[] = "{$code}: balance is {$bank->current_balance} BDT, the ledger adds up to {$sum} BDT.";
        }
        if (Money::cmp($deposited, (string) $bank->total_deposited) !== 0) {
            $out[] = "{$code}: total deposited is {$bank->total_deposited} BDT, the ledger says {$deposited} BDT.";
        }
        if (Money::cmp($redeemed, (string) $bank->total_redeemed) !== 0) {
            $out[] = "{$code}: total redeemed is {$bank->total_redeemed} BDT, the ledger says {$redeemed} BDT.";
        }
        $held = Schema::hasTable('waste_bank_redemptions')
            ? Money::add(...WasteBankRedemption::query()->where('waste_bank_id', $bank->id)->whereIn('status', ['pending', 'approved'])->pluck('amount')->map(fn ($a) => (string) $a)->all())
            : '0.00';
        if (Money::cmp($held, (string) $bank->held_balance) !== 0) {
            $out[] = "{$code}: amount on hold is {$bank->held_balance} BDT, open payout requests add up to {$held} BDT.";
        }
        if (Money::isNegative($bank->available())) {
            $out[] = "{$code}: available balance is negative ({$bank->available()} BDT).";
        }

        return $out;
    }

    /** @return list<string> */
    private function deposit(WasteBankDeposit $d): array
    {
        $out = [];
        if (in_array($d->status, [DepositStatus::Credited, DepositStatus::Reversed], true)) {
            $tx = $d->waste_bank_transaction_id ? WasteBankTransaction::query()->find($d->waste_bank_transaction_id) : null;
            if (! $tx || Money::cmp((string) $tx->amount, (string) $d->total_value) !== 0 || $tx->reference_type !== 'deposit' || (int) $tx->reference_id !== $d->id) {
                $out[] = "{$d->deposit_code}: credited {$d->total_value} BDT but its ledger entry is missing or different.";
            }
            $lines = Money::add(...$d->items()->pluck('value')->map(fn ($v) => (string) ($v ?? '0.00'))->all());
            if (Money::cmp($lines, (string) $d->total_value) !== 0) {
                $out[] = "{$d->deposit_code}: lines add up to {$lines} BDT, the deposit says {$d->total_value} BDT.";
            }
            $award = (int) Reward::query()->where('waste_bank_deposit_id', $d->id)->where('reward_type', RewardType::Recycling->value)->sum('points');
            if ($award !== (int) $d->points) {
                $out[] = "{$d->deposit_code}: {$d->points} points due, {$award} awarded.";
            }
        } elseif (WasteBankTransaction::query()->where('reference_type', 'deposit')->where('reference_id', $d->id)->exists()) {
            $out[] = "{$d->deposit_code}: has a ledger entry but its status is {$d->status->value}.";
        }
        foreach (WasteBankCorrection::query()->where('waste_bank_deposit_id', $d->id)->where('status', CorrectionStatus::Applied->value)->get() as $c) {
            if (! Money::isZero((string) $c->value_change) && ! $c->waste_bank_transaction_id) {
                $out[] = "{$d->deposit_code}: correction {$c->id} was applied without a ledger entry.";
            }
            if ($c->points_change !== 0 && ! $c->reward_id) {
                $out[] = "{$d->deposit_code}: correction {$c->id} changed points without a points entry.";
            }
        }

        return $out;
    }
}
