<?php

namespace App\Services;

use App\Enums\BankTransactionType;
use App\Enums\LedgerDirection;
use App\Enums\RecordStatus;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Collection;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankTransaction;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way waste-bank balances change. Every change writes a ledger row
 * (waste_bank_transactions) and updates the cached balances in the same
 * transaction, with the account row locked, so balance == sum(ledger).
 * Amounts are decimal strings handled with bcmath: no floating-point money.
 *
 * STEP 19:
 * - current_balance = sum of the ledger; held_balance = open payout requests;
 *   available = current - held. Every spending check uses the available amount.
 * - An account that is not active refuses every change. A frozen account (frozen_at set)
 *   still receives deposits and corrections but cannot pay out.
 * - total_deposited counts deposits and their corrections; total_redeemed counts payouts.
 *   A reversal undoes exactly what its entry did, so a reversed deposit lowers
 *   total_deposited and never counts as redeemed. An entry can be reversed once.
 */
class WasteBankService
{
    /** The user's account, created on first use. */
    public function accountFor(User $user): WasteBank
    {
        $existing = WasteBank::where('user_id', $user->id)->first();

        if ($existing) {
            return $existing;
        }

        try {
            // user_id is not mass assignable, so set it explicitly.
            $bank = new WasteBank;
            $bank->forceFill(['user_id' => $user->id])->save();
            $bank->forceFill(['account_code' => 'WB-'.str_pad((string) $bank->id, 6, '0', STR_PAD_LEFT)])->save();

            return $bank->refresh();
        } catch (UniqueConstraintViolationException) {
            // Another request opened the account at the same moment.
            return WasteBank::where('user_id', $user->id)->firstOrFail();
        }
    }

    public function deposit(User $user, string|int|float $amount, ?string $description = null, ?Collection $collection = null): WasteBankTransaction
    {
        return $this->post($this->accountFor($user), BankTransactionType::Deposit, LedgerDirection::Credit, $this->normalise($amount), $description, ['collection' => $collection]);
    }

    public function withdraw(User $user, string|int|float $amount, ?string $description = null): WasteBankTransaction
    {
        return $this->post($this->accountFor($user), BankTransactionType::Withdrawal, LedgerDirection::Debit, $this->normalise($amount), $description, ['spend' => true]);
    }

    /**
     * A ledger entry for a waste bank record (deposit, correction, redemption, adjustment).
     * Call inside the caller's transaction; the account row is locked here.
     *
     * @param  array{reference_type?: string, reference_id?: int, created_by?: int|null, client_key?: string|null, spend?: bool}  $opts
     */
    public function entry(WasteBank $bank, BankTransactionType $type, LedgerDirection $direction, string $amount, ?string $description, array $opts = []): WasteBankTransaction
    {
        return $this->post($bank, $type, $direction, $this->normalise($amount), $description, $opts);
    }

    /**
     * Reverses one entry, once: the opposite direction, the same amount, linked to it. Fails
     * when the money is no longer available (a reversal never makes the balance negative).
     */
    public function reverse(WasteBankTransaction $original, ?User $by, string $reason, ?string $referenceType = null, ?int $referenceId = null): WasteBankTransaction
    {
        if ($original->transaction_type === BankTransactionType::Reversal) {
            throw new ApiException('A reversal cannot be reversed. Make an adjustment instead.', 422);
        }
        if (WasteBankTransaction::query()->where('reversed_transaction_id', $original->id)->exists()) {
            throw new ApiException('This entry was already reversed.', 409);
        }
        $bank = WasteBank::query()->findOrFail($original->waste_bank_id);
        $direction = $original->direction === LedgerDirection::Credit ? LedgerDirection::Debit : LedgerDirection::Credit;

        return $this->post($bank, BankTransactionType::Reversal, $direction, (string) $original->amount, 'Reversal: '.mb_substr($reason, 0, 200), [
            'reverses' => $original, 'created_by' => $by?->id,
            'reference_type' => $referenceType ?? $original->reference_type, 'reference_id' => $referenceId ?? $original->reference_id,
        ]);
    }

    /** Raises held_balance for a new payout request, after checking the available amount. Inside a transaction. */
    public function hold(WasteBank $bank, string $amount): WasteBank
    {
        $amount = $this->normalise($amount);
        $b = $this->lockActive($bank);
        if ($b->frozen_at) {
            throw ApiException::forbidden('This waste bank account is frozen, so payouts are not possible. Contact EcoCycle.');
        }
        if (Money::cmp($this->available($b), $amount) < 0) {
            throw new ApiException("Not enough available balance. You can request at most {$this->available($b)} BDT.", 422);
        }
        $b->forceFill(['held_balance' => Money::add((string) $b->held_balance, $amount)])->save();

        return $b;
    }

    /** Lowers held_balance (rejected, cancelled or expired payout). Inside a transaction. */
    public function release(WasteBank $bank, string $amount): WasteBank
    {
        $amount = $this->normalise($amount);
        $b = WasteBank::query()->lockForUpdate()->findOrFail($bank->id);
        $held = Money::sub((string) $b->held_balance, $amount);
        if (Money::isNegative($held)) {
            throw new \LogicException("Hold of {$amount} BDT is larger than the held balance of account {$b->id}.");
        }
        $b->forceFill(['held_balance' => $held])->save();

        return $b;
    }

    /**
     * A paid payout: lowers the hold and writes the one withdrawal entry, together. The money was
     * already checked when it was held, so this never fails on the balance.
     *
     * @param  array{reference_id: int, created_by?: int|null}  $opts
     */
    public function payHeld(WasteBank $bank, string $amount, string $description, array $opts): WasteBankTransaction
    {
        $amount = $this->normalise($amount);
        $this->release($bank, $amount);

        return $this->post(WasteBank::query()->findOrFail($bank->id), BankTransactionType::Withdrawal, LedgerDirection::Debit, $amount, $description,
            ['reference_type' => 'redemption', 'reference_id' => $opts['reference_id'], 'created_by' => $opts['created_by'] ?? null, 'paying_held' => true]);
    }

    public function available(WasteBank $bank): string
    {
        return Money::sub((string) $bank->current_balance, (string) $bank->held_balance);
    }

    public function freeze(WasteBank $bank, User $admin, string $reason): WasteBank
    {
        $this->assertNotOwn($bank, $admin);

        return DB::transaction(function () use ($bank, $admin, $reason) {
            $b = WasteBank::query()->lockForUpdate()->findOrFail($bank->id);
            if ($b->frozen_at) {
                return $b;
            }
            $b->forceFill(['frozen_at' => now(), 'frozen_by' => $admin->id, 'frozen_reason' => mb_substr($reason, 0, 255)])->save();
            AuditLog::record('waste_bank_frozen', $b, null, ['reason' => $reason], $admin);

            return $b;
        });
    }

    public function unfreeze(WasteBank $bank, User $admin, string $reason): WasteBank
    {
        $this->assertNotOwn($bank, $admin);

        return DB::transaction(function () use ($bank, $admin, $reason) {
            $b = WasteBank::query()->lockForUpdate()->findOrFail($bank->id);
            if (! $b->frozen_at) {
                return $b;
            }
            $old = ['frozen_reason' => $b->frozen_reason];
            $b->forceFill(['frozen_at' => null, 'frozen_by' => null, 'frozen_reason' => null])->save();
            AuditLog::record('waste_bank_unfrozen', $b, $old, ['reason' => $reason], $admin);

            return $b;
        });
    }

    /** Staff never act on their own account. */
    public function assertNotOwn(WasteBank $bank, User $actor): void
    {
        if ((int) $bank->user_id === (int) $actor->id) {
            throw ApiException::forbidden('You cannot change your own waste bank account.');
        }
    }

    /**
     * What an entry does to total_deposited and total_redeemed (in that order), signed.
     * Used when posting and by ecocycle:check-waste-bank, so both always agree.
     *
     * @return array{0: string, 1: string}
     */
    public function totalsEffect(WasteBankTransaction|array $t, ?WasteBankTransaction $reversed = null): array
    {
        $type = $t instanceof WasteBankTransaction ? $t->transaction_type : BankTransactionType::from($t['transaction_type']);
        $direction = $t instanceof WasteBankTransaction ? $t->direction : LedgerDirection::from($t['direction']);
        $amount = (string) ($t instanceof WasteBankTransaction ? $t->amount : $t['amount']);
        $ref = $t instanceof WasteBankTransaction ? $t->reference_type : ($t['reference_type'] ?? null);
        $signed = $direction === LedgerDirection::Credit ? $amount : bcmul($amount, '-1', 2);

        return match ($type) {
            BankTransactionType::Deposit => [$signed, '0.00'],
            BankTransactionType::Withdrawal => ['0.00', $amount],
            BankTransactionType::Adjustment => $ref === 'correction' ? [$signed, '0.00'] : ['0.00', '0.00'],
            BankTransactionType::Reversal => $reversed
                ? array_map(fn (string $v) => bcmul($v, '-1', 2), $this->totalsEffect($reversed))
                : ['0.00', '0.00'],
        };
    }

    // -----------------------------------------------------------------------------------------

    /** @param array<string, mixed> $opts */
    private function post(WasteBank $bank, BankTransactionType $type, LedgerDirection $direction, string $amount, ?string $description, array $opts = []): WasteBankTransaction
    {
        return DB::transaction(function () use ($bank, $type, $direction, $amount, $description, $opts) {
            if (! empty($opts['client_key']) && ($done = WasteBankTransaction::query()->where('client_key', $opts['client_key'])->first())) {
                return $done; // a retry with the same key: the entry already exists
            }
            $b = $this->lockActive($bank);
            $credit = $direction === LedgerDirection::Credit;
            $newBalance = $credit ? Money::add((string) $b->current_balance, $amount) : Money::sub((string) $b->current_balance, $amount);

            if (! $credit) {
                // Paying a held payout already reserved the money; anything else may only use the available amount.
                $limit = empty($opts['paying_held']) ? $this->available($b) : (string) $b->current_balance;
                if (Money::cmp($limit, $amount) < 0) {
                    throw new ApiException('Insufficient waste bank balance.', 422);
                }
                if (! empty($opts['spend']) && $b->frozen_at) {
                    throw ApiException::forbidden('This waste bank account is frozen, so payouts are not possible.');
                }
            }

            $tx = new WasteBankTransaction;
            $tx->forceFill([
                'waste_bank_id' => $b->id,
                'transaction_type' => $type,
                'direction' => $direction,
                'amount' => $amount,
                'balance_after' => $newBalance,
                'collection_id' => ($opts['collection'] ?? null)?->id,
                'reference_type' => $opts['reference_type'] ?? null,
                'reference_id' => $opts['reference_id'] ?? null,
                'reversed_transaction_id' => ($opts['reverses'] ?? null)?->id,
                'description' => $description !== null ? mb_substr($description, 0, 255) : null,
                'created_by' => $opts['created_by'] ?? null,
                'client_key' => $opts['client_key'] ?? null,
                'transacted_at' => now(),
            ]);
            [$deposited, $redeemed] = $this->totalsEffect($tx, $opts['reverses'] ?? null);
            $tx->save();

            $b->forceFill([
                'current_balance' => $newBalance,
                'total_deposited' => Money::add((string) $b->total_deposited, $deposited),
                'total_redeemed' => Money::add((string) $b->total_redeemed, $redeemed),
            ])->save();

            return $tx;
        });
    }

    private function lockActive(WasteBank $bank): WasteBank
    {
        /** @var WasteBank $b */
        $b = WasteBank::query()->lockForUpdate()->findOrFail($bank->id);
        if ($b->status !== RecordStatus::Active) {
            throw ApiException::forbidden('This waste bank account is not active.');
        }

        return $b;
    }

    private function normalise(string|int|float $amount): string
    {
        // Floats are only accepted from old callers and turned into a string at once; nothing is calculated with them.
        $value = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);

        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value) || bccomp($value, '0', 2) <= 0) {
            throw new InvalidArgumentException('Amount must be a positive number with at most two decimals.');
        }

        return bcadd($value, '0', 2);
    }
}
