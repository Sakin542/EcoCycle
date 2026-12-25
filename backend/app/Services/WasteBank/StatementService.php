<?php

namespace App\Services\WasteBank;

use App\Enums\CorrectionStatus;
use App\Enums\DepositStatus;
use App\Enums\LedgerDirection;
use App\Enums\RewardStatus;
use App\Enums\RewardType;
use App\Exceptions\ApiException;
use App\Models\Reward;
use App\Models\WasteBank;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankStatement;
use App\Models\WasteBankTransaction;
use App\Support\Money;
use App\Support\Pdf\PdfFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * STEP 19 Part D: monthly statements.
 *
 * - Months follow Asia/Dhaka. Opening balance = balance after the last entry before the month.
 * - Opening + in - out must equal the closing balance AND every entry's balance_after must match
 *   the running total. If not, no PDF is made and the admins are told.
 * - One statement per account and month (UNIQUE); running again never makes a second file.
 *   Late corrections are entries of the month they are made in, so an old statement never changes.
 * - The PDF (mPDF, Lohit Bengali for Bangla, the ৳ sign) is on the private disk.
 */
class StatementService
{
    public function __construct(
        private readonly WasteBankPresenter $present,
        private readonly WasteBankNotifier $notify,
        private readonly MaterialPriceService $prices,
    ) {}

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} start and end (exclusive) in UTC */
    public function period(string $month): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $this->prices->timezone());

        return [$start->utc(), $start->addMonth()->utc()];
    }

    public function lastMonth(): string
    {
        return CarbonImmutable::now($this->prices->timezone())->startOfMonth()->subMonth()->format('Y-m');
    }

    /** Past, complete months only, and not before the account existed. */
    public function assertCanRequest(WasteBank $bank, string $month): void
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new ApiException('Choose a month as YYYY-MM.', 422);
        }
        $current = CarbonImmutable::now($this->prices->timezone())->format('Y-m');
        if ($month >= $current) {
            throw new ApiException('A statement is made after the month has ended.', 422);
        }
        $opened = CarbonImmutable::parse($bank->created_at)->setTimezone($this->prices->timezone())->format('Y-m');
        if ($month < $opened) {
            throw new ApiException('Your waste bank account did not exist yet in that month.', 422);
        }
    }

    /** Accounts that need last month's statement: entries in the month, or money at its end. @return Collection<int, int> */
    public function accountsFor(string $month): Collection
    {
        [$start, $end] = $this->period($month);
        $withEntries = WasteBankTransaction::query()->whereBetween('transacted_at', [$start, $end->subSecond()])->distinct()->pluck('waste_bank_id');
        $withBalance = WasteBank::query()->where('created_at', '<', $end)->get(['id'])->filter(function (WasteBank $b) use ($end) {
            $last = WasteBankTransaction::query()->where('waste_bank_id', $b->id)->where('transacted_at', '<', $end)->orderByDesc('transacted_at')->orderByDesc('id')->value('balance_after');

            return $last !== null && ! Money::isZero((string) $last);
        })->pluck('id');

        return $withEntries->merge($withBalance)->unique()->sort()->values();
    }

    /** Makes the statement once. A ready one is returned as it is; a failed one is tried again. */
    public function generate(WasteBank $bank, string $month): WasteBankStatement
    {
        $existing = WasteBankStatement::query()->where('waste_bank_id', $bank->id)->where('month', $month)->first();
        if ($existing && $existing->status === 'ready') {
            return $existing;
        }
        $data = $this->data($bank, $month);
        $s = $existing ?? new WasteBankStatement;
        $s->forceFill([
            'waste_bank_id' => $bank->id, 'month' => $month,
            'opening_balance' => $data['opening'], 'total_in' => $data['in'], 'total_out' => $data['out'], 'closing_balance' => $data['closing'],
            'held_at_end' => $data['held'], 'entries' => count($data['rows']), 'points' => $data['points'],
        ]);
        if ($data['problems']) {
            $s->forceFill(['status' => 'failed', 'error' => mb_substr(implode(' ', $data['problems']), 0, 255), 'path' => null]);
            $this->save($s);
            $this->notify->checkFailed("Statement {$month} not made for {$bank->account_code}", $data['problems'], "statement:{$bank->id}:{$month}:failed");

            return $s;
        }
        $path = config('ecocycle.waste_bank.statements.folder')."/{$bank->id}/{$month}-".Str::random(20).'.pdf';
        Storage::disk(config('ecocycle.waste_bank.statements.disk'))->put($path, $this->pdf($bank, $month, $data));
        $s->forceFill(['status' => 'ready', 'error' => null, 'path' => $path]);
        if (! $this->save($s)) {
            Storage::disk(config('ecocycle.waste_bank.statements.disk'))->delete($path); // another worker made it a moment earlier

            return WasteBankStatement::query()->where('waste_bank_id', $bank->id)->where('month', $month)->firstOrFail();
        }
        $this->notify->statementReady($s->load('bank.user'));

        return $s;
    }

    /** Everything a statement shows, in BDT strings. @return array<string, mixed> */
    public function data(WasteBank $bank, string $month): array
    {
        [$start, $end] = $this->period($month);
        $opening = (string) (WasteBankTransaction::query()->where('waste_bank_id', $bank->id)->where('transacted_at', '<', $start)
            ->orderByDesc('transacted_at')->orderByDesc('id')->value('balance_after') ?? '0.00');
        $entries = WasteBankTransaction::query()->where('waste_bank_id', $bank->id)->where('transacted_at', '>=', $start)->where('transacted_at', '<', $end)
            ->orderBy('transacted_at')->orderBy('id')->get();
        $problems = [];
        $running = Money::add($opening);
        $in = '0.00';
        $out = '0.00';
        foreach ($entries as $t) {
            if ($t->direction === LedgerDirection::Credit) {
                $in = Money::add($in, (string) $t->amount);
                $running = Money::add($running, (string) $t->amount);
            } else {
                $out = Money::add($out, (string) $t->amount);
                $running = Money::sub($running, (string) $t->amount);
            }
            if (Money::cmp($running, (string) $t->balance_after) !== 0) {
                $problems[] = "Entry {$t->id}: balance after is {$t->balance_after}, the running total is {$running}.";
            }
        }
        $closing = Money::sub(Money::add($opening, $in), $out);
        $lastAfter = $entries->last()?->balance_after;
        if ($lastAfter !== null && Money::cmp($closing, (string) $lastAfter) !== 0) {
            $problems[] = "Opening {$opening} + in {$in} - out {$out} = {$closing}, but the last entry says {$lastAfter}.";
        }

        $held = Money::add(...WasteBankRedemption::query()->where('waste_bank_id', $bank->id)->where('created_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '>=', $end))
            ->where(fn ($q) => $q->whereNull('decided_at')->orWhere('decided_at', '>=', $end))
            ->pluck('amount')->map(fn ($a) => (string) $a)->all());
        $open = WasteBankRedemption::query()->where('waste_bank_id', $bank->id)->where('created_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '>=', $end))
            ->where(fn ($q) => $q->whereNull('decided_at')->orWhere('decided_at', '>=', $end))->get();

        // kg by material and grade: deposits credited in the month, plus corrections made in it.
        $kg = [];
        WasteBankDeposit::query()->where('waste_bank_id', $bank->id)->whereIn('status', [DepositStatus::Credited->value, DepositStatus::Reversed->value])
            ->where('credited_at', '>=', $start)->where('credited_at', '<', $end)->with('items.category:id,name')->get()
            ->each(function (WasteBankDeposit $d) use (&$kg) {
                foreach ($d->items as $l) {
                    if (bccomp((string) $l->accepted_weight_kg, '0', 2) > 0) {
                        $key = ($l->category?->name ?? 'Material').'|'.$l->grade;
                        $kg[$key] = bcadd($kg[$key] ?? '0', (string) $l->accepted_weight_kg, 2);
                    }
                }
            });
        WasteBankCorrection::query()->whereHas('deposit', fn ($q) => $q->where('waste_bank_id', $bank->id))->where('status', CorrectionStatus::Applied->value)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->with('submissionItem.category:id,name')->get()
            ->each(function (WasteBankCorrection $c) use (&$kg) {
                $name = $c->submissionItem?->category?->name ?? 'Material';
                foreach ([[$c->before, '-1'], [$c->after, '1']] as [$side, $sign]) {
                    if (! empty($side['grade']) && isset($side['accepted_weight_kg']) && bccomp((string) $side['accepted_weight_kg'], '0', 2) > 0) {
                        $key = "{$name}|{$side['grade']}";
                        $kg[$key] = bcadd($kg[$key] ?? '0', bcmul((string) $side['accepted_weight_kg'], $sign, 2), 2);
                    }
                }
            });
        ksort($kg);

        $rewards = Reward::query()->where('user_id', $bank->user_id)->where('status', RewardStatus::Approved->value)->where('awarded_at', '>=', $start)->where('awarded_at', '<', $end);
        $points = (int) (clone $rewards)->where('transaction_type', LedgerDirection::Credit->value)->sum('points')
            - (int) (clone $rewards)->where('transaction_type', LedgerDirection::Debit->value)->where('reward_type', RewardType::Reversal->value)->sum('points');

        return [
            'opening' => $opening, 'in' => $in, 'out' => $out, 'closing' => $closing, 'held' => $held,
            'rows' => $this->present->rows($entries)->all(),
            'open_requests' => $open->map(fn ($r) => ['code' => $r->redemption_code, 'amount' => (string) $r->amount, 'method' => $r->method->label()])->all(),
            'kg' => collect($kg)->map(fn ($v, $k) => ['material' => explode('|', $k)[0], 'grade' => explode('|', $k)[1], 'kg' => $v])->values()->all(),
            'points' => $points,
            'problems' => $problems,
        ];
    }

    /** The PDF bytes. @param array<string, mixed> $data */
    public function pdf(WasteBank $bank, string $month, array $data): string
    {
        $html = view('pdf.waste-bank-statement', [
            'bank' => $bank->loadMissing('user'),
            'month' => CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y'),
            'monthCode' => $month,
            'd' => $data,
            'tz' => $this->prices->timezone(),
            'created' => CarbonImmutable::now($this->prices->timezone())->format('j M Y, H:i'),
        ])->render();

        return PdfFactory::quietly(function () use ($html, $bank, $month) {
            $pdf = PdfFactory::make("EcoCycle waste bank statement {$bank->account_code} {$month}");
            $pdf->SetHTMLFooter('<table width="100%" style="font-size:8pt;color:#6b7280"><tr><td>EcoCycle · '.e($bank->account_code).' · '.e($month).'</td><td align="right">Page {PAGENO} of {nbpg}</td></tr></table>');
            $pdf->WriteHTML($html);

            return $pdf->Output('', 'S');
        });
    }

    private function save(WasteBankStatement $s): bool
    {
        try {
            DB::transaction(fn () => $s->save());

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
