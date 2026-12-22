<?php

namespace App\Services;

use App\Enums\BankTransactionType;
use App\Enums\LedgerDirection;
use App\Enums\RecordStatus;
use App\Exceptions\ApiException;
use App\Models\Collection;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way waste-bank balances change. Every change writes a ledger row
 * (waste_bank_transactions) and updates the cached balances in the same
 * transaction, with the account row locked, so balance == sum(ledger).
 * Amounts are decimal strings handled with bcmath: no floating-point money.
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

            return $bank->refresh();
        } catch (UniqueConstraintViolationException) {
            // Another request opened the account at the same moment.
            return WasteBank::where('user_id', $user->id)->firstOrFail();
        }
    }

    public function deposit(User $user, string|int|float $amount, ?string $description = null, ?Collection $collection = null): WasteBankTransaction
    {
        return $this->post($user, BankTransactionType::Deposit, LedgerDirection::Credit, $amount, $description, $collection);
    }

    public function withdraw(User $user, string|int|float $amount, ?string $description = null): WasteBankTransaction
    {
        return $this->post($user, BankTransactionType::Withdrawal, LedgerDirection::Debit, $amount, $description);
    }

    private function post(
        User $user,
        BankTransactionType $type,
        LedgerDirection $direction,
        string|int|float $amount,
        ?string $description,
        ?Collection $collection = null,
    ): WasteBankTransaction {
        $amount = $this->normalise($amount);
        $this->accountFor($user);

        return DB::transaction(function () use ($user, $type, $direction, $amount, $description, $collection) {
            /** @var WasteBank $bank */
            $bank = WasteBank::where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            if ($bank->status !== RecordStatus::Active) {
                throw ApiException::forbidden('This waste bank account is not active.');
            }

            $credit = $direction === LedgerDirection::Credit;
            $newBalance = $credit
                ? bcadd($bank->current_balance, $amount, 2)
                : bcsub($bank->current_balance, $amount, 2);

            if (bccomp($newBalance, '0', 2) < 0) {
                throw new ApiException('Insufficient waste bank balance.', 422);
            }

            $bank->forceFill([
                'current_balance' => $newBalance,
                'total_deposited' => $credit ? bcadd($bank->total_deposited, $amount, 2) : $bank->total_deposited,
                'total_redeemed' => $credit ? $bank->total_redeemed : bcadd($bank->total_redeemed, $amount, 2),
            ])->save();

            return $bank->transactions()->create([
                'transaction_type' => $type,
                'direction' => $direction,
                'amount' => $amount,
                'balance_after' => $newBalance,
                'collection_id' => $collection?->id,
                'description' => $description,
                'transacted_at' => now(),
            ]);
        });
    }

    private function normalise(string|int|float $amount): string
    {
        $value = is_float($amount) ? number_format($amount, 2, '.', '') : (string) $amount;

        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value) || bccomp($value, '0', 2) <= 0) {
            throw new InvalidArgumentException('Amount must be a positive number with at most two decimals.');
        }

        return bcadd($value, '0', 2);
    }
}
