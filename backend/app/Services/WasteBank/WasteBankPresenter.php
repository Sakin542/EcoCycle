<?php

namespace App\Services\WasteBank;

use App\Enums\BankTransactionType;
use App\Enums\LedgerDirection;
use App\Models\WasteBank;
use App\Models\WasteBankAdjustment;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankTransaction;
use App\Support\SafeCsv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19: how a waste bank account and its ledger look in the API, the CSV export and the
 * statement: date, type, materials, center, money in or out, balance after, code and status.
 * Money is always a decimal string. Receiver details are never part of any row.
 */
class WasteBankPresenter
{
    public function __construct(private readonly DepositService $deposits) {}

    /** @return array<string, mixed> */
    public function account(WasteBank $bank): array
    {
        return [
            'id' => $bank->id,
            'account_code' => $bank->account_code,
            'currency' => config('ecocycle.waste_bank.currency'),
            'current_balance' => (string) $bank->current_balance,
            'held_balance' => (string) $bank->held_balance,
            'available_balance' => $bank->available(),
            'total_deposited' => (string) $bank->total_deposited,
            'total_redeemed' => (string) $bank->total_redeemed,
            'status' => $bank->status?->value,
            'frozen' => $bank->isFrozen(),
            'frozen_reason' => $bank->frozen_reason,
            'frozen_at' => $bank->frozen_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $f @return Builder<WasteBankTransaction> */
    public function query(WasteBank $bank, array $f): Builder
    {
        $tz = config('ecocycle.waste_bank.timezone');

        return WasteBankTransaction::query()->where('waste_bank_id', $bank->id)
            ->when($f['type'] ?? null, fn ($q, $t) => $q->where('transaction_type', $t))
            ->when($f['direction'] ?? null, fn ($q, $d) => $q->where('direction', $d))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('transacted_at', '>=', now()->parse($d, $tz)->startOfDay()->utc()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('transacted_at', '<', now()->parse($d, $tz)->addDay()->startOfDay()->utc()))
            ->when($f['search'] ?? null, function ($q, $code) {
                $code = strtoupper(trim($code));
                $q->where(function ($q) use ($code) {
                    $q->whereIn('id', WasteBankTransaction::query()->select('id')->where('reference_type', 'deposit')
                        ->whereIn('reference_id', WasteBankDeposit::query()->select('id')->where('deposit_code', 'like', "%{$code}%")));
                    $q->orWhereIn('id', WasteBankTransaction::query()->select('id')->where('reference_type', 'correction')
                        ->whereIn('reference_id', WasteBankCorrection::query()->select('waste_bank_corrections.id')
                            ->join('waste_bank_deposits', 'waste_bank_deposits.id', '=', 'waste_bank_corrections.waste_bank_deposit_id')->where('deposit_code', 'like', "%{$code}%")));
                    if (Schema::hasTable('waste_bank_redemptions')) {
                        $q->orWhereIn('id', WasteBankTransaction::query()->select('id')->where('reference_type', 'redemption')
                            ->whereIn('reference_id', WasteBankRedemption::query()->select('id')->where('redemption_code', 'like', "%{$code}%")));
                    }
                    if (preg_match('/^(?:ADJ|TX)-0*(\d+)$/', $code, $m)) {
                        $q->orWhere(fn ($q) => $q->where('reference_type', 'adjustment')->where('reference_id', (int) $m[1]))->orWhere('id', (int) $m[1]);
                    }
                });
            })
            ->orderByDesc('transacted_at')->orderByDesc('id');
    }

    /** @param iterable<WasteBankTransaction> $rows @return Collection<int, array<string, mixed>> */
    public function rows(iterable $rows): Collection
    {
        $rows = collect($rows);
        $ids = fn (string $type) => $rows->where('reference_type', $type)->pluck('reference_id')->filter()->unique()->values()->all();
        $deposits = WasteBankDeposit::query()->with(['center:id,name', 'items.category:id,name', 'items.item:id,name'])->whereKey($ids('deposit'))->get()->keyBy('id');
        $corrections = WasteBankCorrection::query()->with(['deposit.center:id,name', 'submissionItem.category:id,name'])->whereKey($ids('correction'))->get()->keyBy('id');
        $redemptions = Schema::hasTable('waste_bank_redemptions')
            ? WasteBankRedemption::query()->with('center:id,name')->whereKey($ids('redemption'))->get()->keyBy('id') : collect();
        $reversed = WasteBankTransaction::query()->whereKey($rows->pluck('reversed_transaction_id')->filter()->all())->get()->keyBy('id');
        $reversedIds = WasteBankTransaction::query()->whereIn('reversed_transaction_id', $rows->pluck('id')->all())->pluck('reversed_transaction_id')->flip();

        return $rows->map(function (WasteBankTransaction $t) use ($deposits, $corrections, $redemptions, $reversed, $reversedIds) {
            $code = 'TX-'.str_pad((string) $t->id, 6, '0', STR_PAD_LEFT);
            $materials = null;
            $center = null;
            $path = null;
            if ($t->reference_type === 'deposit' && ($d = $deposits->get($t->reference_id))) {
                $code = $d->deposit_code;
                $center = $d->center?->name;
                $materials = $this->materials($d);
                $path = "/dashboard/waste-bank/deposits/{$d->id}";
            } elseif ($t->reference_type === 'correction' && ($c = $corrections->get($t->reference_id))) {
                $code = ($c->deposit?->deposit_code ?? 'WBD').'-C'.$c->id;
                $center = $c->deposit?->center?->name;
                $materials = $c->submissionItem?->category?->name;
                $path = "/dashboard/waste-bank/deposits/{$c->waste_bank_deposit_id}";
            } elseif ($t->reference_type === 'redemption' && ($r = $redemptions->get($t->reference_id))) {
                $code = $r->redemption_code;
                $center = $r->center?->name;
                $materials = $r->method->label();
            } elseif ($t->reference_type === 'adjustment') {
                $code = 'ADJ-'.str_pad((string) $t->reference_id, 6, '0', STR_PAD_LEFT);
            }
            $in = $t->direction === LedgerDirection::Credit;

            return [
                'id' => $t->id,
                'date' => $t->transacted_at?->toIso8601String(),
                'type' => $t->transaction_type?->value,
                'type_label' => $this->typeLabel($t),
                'code' => $code,
                'materials' => $materials,
                'center' => $center,
                'description' => $t->description,
                'direction' => $t->direction?->value,
                'amount' => (string) $t->amount,
                'amount_in' => $in ? (string) $t->amount : null,
                'amount_out' => $in ? null : (string) $t->amount,
                'balance_after' => (string) $t->balance_after,
                'status' => $reversedIds->has($t->id) ? 'reversed' : 'posted',
                'status_label' => $reversedIds->has($t->id) ? 'Reversed' : 'Done',
                'reverses' => $t->reversed_transaction_id ? ($reversed->get($t->reversed_transaction_id)?->id) : null,
                'path' => $path,
            ];
        })->values();
    }

    public function csv(Collection $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['date', 'type', 'code', 'materials', 'center', 'in_bdt', 'out_bdt', 'balance_after_bdt', 'status']);
        $tz = config('ecocycle.waste_bank.timezone');
        foreach ($rows as $r) {
            fputcsv($out, SafeCsv::row([
                $r['date'] ? now()->parse($r['date'])->setTimezone($tz)->format('Y-m-d H:i') : '', $r['type_label'], $r['code'], $r['materials'], $r['center'],
                $r['amount_in'], $r['amount_out'], $r['balance_after'], $r['status_label'],
            ]));
        }
        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);
    }

    /** @return array<string, mixed> */
    public function deposit(WasteBankDeposit $d, bool $detail = false): array
    {
        $row = [
            'id' => $d->id,
            'deposit_code' => $d->deposit_code,
            'submission' => ['id' => $d->recycling_submission_id, 'code' => $d->submission?->submission_code],
            'center' => $d->center ? ['id' => $d->center->id, 'name' => $d->center->name] : null,
            'received_on' => $d->received_on?->toDateString(),
            'total_weight_kg' => (string) $d->total_weight_kg,
            'rejected_weight_kg' => (string) $d->rejected_weight_kg,
            'total_value' => (string) $d->total_value,
            'value_now' => $this->deposits->valueNow($d),
            'points' => (int) $d->points,
            'points_now' => $this->deposits->pointsNow($d),
            'status' => $d->status?->value,
            'status_label' => $d->status?->label(),
            'status_icon' => $d->status?->icon(),
            'credited_at' => $d->credited_at?->toIso8601String(),
            'reason' => $d->reason,
            'missing_prices' => $d->missing_prices,
            'materials' => $this->materials($d),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
        if ($detail) {
            $row['lines'] = $this->deposits->lines($d)->all();
            $row['points_rule'] = ['per_kg' => config('ecocycle.waste_bank.points.per_kg'), 'grade_factor' => config('ecocycle.waste_bank.points.grade_factor'),
                'text' => 'Points: '.config('ecocycle.waste_bank.points.per_kg').' per accepted kg × grade factor (A 1.2, B 1.0, C 0.5), all lines added, then rounded down.'];
            $row['corrections'] = $d->corrections()->get()->map(fn (WasteBankCorrection $c) => $this->correction($c))->all();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    public function correction(WasteBankCorrection $c): array
    {
        return [
            'id' => $c->id,
            'deposit_id' => $c->waste_bank_deposit_id,
            'deposit_code' => $c->deposit?->deposit_code,
            'before' => $c->before,
            'after' => $c->after,
            'value_change' => (string) $c->value_change,
            'points_change' => (int) $c->points_change,
            'status' => $c->status?->value,
            'status_label' => $c->status?->label(),
            'status_icon' => $c->status?->icon(),
            'reason' => $c->reason,
            'decision_note' => $c->decision_note,
            'created_at' => $c->created_at?->toIso8601String(),
            'decided_at' => $c->decided_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function adjustment(WasteBankAdjustment $a): array
    {
        return [
            'id' => $a->id,
            'code' => 'ADJ-'.str_pad((string) $a->id, 6, '0', STR_PAD_LEFT),
            'account' => $a->bank ? ['id' => $a->bank->id, 'account_code' => $a->bank->account_code, 'name' => $a->bank->user?->name] : null,
            'kind' => $a->kind,
            'amount' => (string) $a->amount,
            'target_transaction_id' => $a->target_transaction_id,
            'reason' => $a->reason,
            'status' => $a->status,
            'requested_by' => $a->requester ? ['id' => $a->requester->id, 'name' => $a->requester->name] : null,
            'decided_by' => $a->decider ? ['id' => $a->decider->id, 'name' => $a->decider->name] : null,
            'decision_note' => $a->decision_note,
            'needs_second_approval' => $a->status === 'pending',
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    private function typeLabel(WasteBankTransaction $t): string
    {
        return match ($t->transaction_type) {
            BankTransactionType::Deposit => 'Deposit',
            BankTransactionType::Withdrawal => 'Payout',
            BankTransactionType::Adjustment => $t->reference_type === 'correction' ? 'Correction' : 'Adjustment',
            BankTransactionType::Reversal => 'Reversal',
            default => ucfirst((string) $t->transaction_type?->value),
        };
    }

    private function materials(WasteBankDeposit $d): string
    {
        return $d->items->filter(fn ($l) => bccomp((string) $l->accepted_weight_kg, '0', 2) > 0)
            ->map(fn ($l) => trim(($l->category?->name ?? 'Material').($l->item ? ' · '.$l->item->name : ''))." {$l->accepted_weight_kg} kg ({$l->grade})")->implode(', ');
    }
}
