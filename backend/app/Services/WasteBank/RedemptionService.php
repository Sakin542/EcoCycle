<?php

namespace App\Services\WasteBank;

use App\Enums\RedemptionMethod;
use App\Enums\WasteBankRedemptionStatus as Status;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\RecyclingCenter;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankRedemptionHistory;
use App\Services\WasteBankService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * STEP 19 Part C: payouts. The app never sends money.
 *
 * - Request: verified email, password typed again, at least the minimum, at most the daily
 *   maximum (Dhaka day), one open request at a time. The account row is locked, the available
 *   amount checked, then held_balance raised: two requests at once never spend the same money.
 * - Paid: in one transaction the hold goes down and ONE withdrawal entry is written. Rejected,
 *   cancelled or expired: only the hold goes down, exactly once. The ledger shows real payments.
 * - Cash: after approval the resident creates a 6-digit code (48 hours; only its hash is
 *   stored; locked after 5 wrong tries). The center manager enters it and confirms.
 * - Wallet / bank: staff send it by hand outside the app, then record the reference number.
 * - Above the limit the approver cannot be the payer. Staff never approve or pay their own.
 * - Receiver details never leave this service except through receiverFor() (audited).
 */
class RedemptionService
{
    public function __construct(
        private readonly WasteBankService $banks,
        private readonly WasteBankNotifier $notify,
        private readonly MaterialPriceService $prices,
    ) {}

    /** @param array<string, mixed> $data amount, method, recycling_center_id?, receiver?, password, client_key? */
    public function request(User $user, array $data): WasteBankRedemption
    {
        if (! empty($data['client_key']) && ($done = WasteBankRedemption::query()->where('client_key', $data['client_key'])->first())) {
            abort_unless((int) $done->bank?->user_id === (int) $user->id, 404);

            return $done; // a retry of the same request
        }
        if (! $user->hasVerifiedEmail()) {
            throw ApiException::forbidden('Verify your email address before asking for a payout.');
        }
        if (! Hash::check((string) ($data['password'] ?? ''), (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'The password is not correct.']);
        }

        return $this->open($user, $data);
    }

    /**
     * The request itself, after the caller checked the verified email and the password (request()
     * does; the development seeder calls this directly because it never knows a password).
     *
     * @param  array<string, mixed>  $data
     */
    public function open(User $user, array $data): WasteBankRedemption
    {
        if (! empty($data['client_key']) && ($done = WasteBankRedemption::query()->where('client_key', $data['client_key'])->first())) {
            return $done;
        }
        try {
            $amount = Money::parse((string) ($data['amount'] ?? ''), 2, false, 8);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount in BDT with at most 2 decimals.']);
        }
        $min = Money::parse((string) config('ecocycle.waste_bank.redemption.min'));
        if (Money::cmp($amount, $min) < 0) {
            throw ValidationException::withMessages(['amount' => "The minimum payout is {$min} BDT."]);
        }
        $method = RedemptionMethod::from($data['method']);
        [$centerId, $receiver, $masked] = $this->receiver($method, $data);

        $bank = $this->banks->accountFor($user);
        $r = DB::transaction(function () use ($bank, $user, $amount, $method, $centerId, $receiver, $masked, $data) {
            $b = WasteBank::query()->lockForUpdate()->findOrFail($bank->id); // serialises this resident's requests
            if (WasteBankRedemption::query()->where('waste_bank_id', $b->id)->whereIn('status', Status::open())->exists()) {
                throw new ApiException('You already have an open payout request. Wait until it is paid, or cancel it.', 422);
            }
            $today = $this->prices->today();
            $usedToday = Money::add(...WasteBankRedemption::query()->where('waste_bank_id', $b->id)->whereDate('requested_on', $today)
                ->whereIn('status', [Status::Pending->value, Status::Approved->value, Status::Paid->value])->pluck('amount')->map(fn ($a) => (string) $a)->all());
            $max = Money::parse((string) config('ecocycle.waste_bank.redemption.max_per_day'));
            if (Money::cmp(Money::add($usedToday, $amount), $max) > 0) {
                $left = Money::sub($max, $usedToday);
                throw ValidationException::withMessages(['amount' => "You can ask for at most {$max} BDT per day. Left today: ".(Money::isNegative($left) ? '0.00' : $left).' BDT.']);
            }
            $this->banks->hold($b, $amount); // checks active, frozen and the available amount

            $r = new WasteBankRedemption;
            $r->forceFill([
                'redemption_code' => $this->code(), 'waste_bank_id' => $b->id, 'amount' => $amount, 'method' => $method,
                'recycling_center_id' => $centerId, 'receiver_details' => $receiver, 'receiver_masked' => $masked,
                'status' => Status::Pending, 'requested_on' => $today, 'client_key' => $data['client_key'] ?? null,
            ])->save();
            $this->history($r, null, Status::Pending, $user, 'Requested.');

            return $r;
        });
        $this->notify->redemptionRequested($r);

        return $r;
    }

    public function cancel(WasteBankRedemption $redemption, User $user): WasteBankRedemption
    {
        return $this->close($redemption, $user, Status::Cancelled, 'Cancelled by the resident.', [Status::Pending]);
    }

    public function reject(WasteBankRedemption $redemption, User $admin, string $reason): WasteBankRedemption
    {
        $this->assertNotOwnRequest($redemption, $admin);
        $r = $this->close($redemption, $admin, Status::Rejected, $reason, [Status::Pending, Status::Approved]);
        $this->notify->redemption($r->load(['bank.user', 'center']), 'rejected');

        return $r;
    }

    /** Daily: approved requests not paid within the limit expire; their hold goes back. */
    public function expireDue(): int
    {
        $n = 0;
        $cutoff = now()->subDays((int) config('ecocycle.waste_bank.redemption.expire_after_days', 14));
        WasteBankRedemption::query()->where('status', Status::Approved->value)->where('approved_at', '<', $cutoff)->pluck('id')
            ->each(function (int $id) use (&$n) {
                $r = $this->close(WasteBankRedemption::query()->findOrFail($id), null, Status::Expired, 'Not paid within '.config('ecocycle.waste_bank.redemption.expire_after_days').' days.', [Status::Approved]);
                if ($r->status === Status::Expired && $r->wasChanged('status')) {
                    $this->notify->redemption($r->load(['bank.user', 'center']), 'expired');
                    $n++;
                }
            });

        return $n;
    }

    public function approve(WasteBankRedemption $redemption, User $admin): WasteBankRedemption
    {
        $this->assertNotOwnRequest($redemption, $admin);
        $r = DB::transaction(function () use ($redemption, $admin) {
            $r = WasteBankRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if ($r->status !== Status::Pending) {
                throw new ApiException('Only a request that waits can be approved.', 409);
            }
            if (WasteBank::query()->whereKey($r->waste_bank_id)->value('frozen_at')) {
                throw new ApiException('The account is frozen. Unfreeze it or reject the request.', 409);
            }
            $r->forceFill(['status' => Status::Approved, 'approved_by' => $admin->id, 'approved_at' => now()])->save();
            $this->history($r, Status::Pending, Status::Approved, $admin, 'Approved.');

            return $r;
        });
        $this->notify->redemption($r->load(['bank.user', 'center']), 'approved');

        return $r;
    }

    /**
     * The resident makes a new 6-digit cash code (approved cash requests only). Returns the code
     * once; only its hash is kept. A new code replaces the old one and resets the tries.
     */
    public function newCashCode(WasteBankRedemption $redemption, User $user): array
    {
        return DB::transaction(function () use ($redemption, $user) {
            $r = WasteBankRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if ((int) $r->bank?->user_id !== (int) $user->id) {
                abort(404);
            }
            if ($r->method !== RedemptionMethod::CashAtCenter || $r->status !== Status::Approved) {
                throw new ApiException('A cash code is only for an approved cash payout.', 409);
            }
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $expires = now()->addHours((int) config('ecocycle.waste_bank.redemption.cash_code_hours', 48));
            $r->forceFill(['cash_code_hash' => Hash::make($code), 'cash_code_expires_at' => $expires, 'cash_code_tries' => 0, 'cash_code_locked_at' => null])->save();

            return ['code' => $code, 'expires_at' => $expires->toIso8601String()];
        });
    }

    /** Center manager: find an approved cash payout at one of their centers by its code (RD-...). */
    public function findForCenter(User $manager, string $code): WasteBankRedemption
    {
        $r = WasteBankRedemption::query()->where('redemption_code', strtoupper(trim($code)))->where('method', RedemptionMethod::CashAtCenter->value)
            ->whereIn('recycling_center_id', $this->managedCenterIds($manager) ?: [0])->first();
        if (! $r) {
            throw new ApiException('No cash payout with this code at your center.', 404);
        }

        return $r;
    }

    /** Center manager: the resident shows the 6-digit code; the manager confirms the cash payment. */
    public function payCash(WasteBankRedemption $redemption, User $manager, string $code): WasteBankRedemption
    {
        $result = DB::transaction(function () use ($redemption, $manager, $code) {
            $r = WasteBankRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if (! in_array((int) $r->recycling_center_id, $this->managedCenterIds($manager), true) || $r->method !== RedemptionMethod::CashAtCenter) {
                abort(404);
            }
            if ($r->status === Status::Paid) {
                throw new ApiException('This payout was already paid.', 409);
            }
            if ($r->status !== Status::Approved) {
                throw new ApiException('Only an approved payout can be paid.', 409);
            }
            $this->assertCanPay($r, $manager);
            if ($r->cash_code_locked_at) {
                throw new ApiException('Too many wrong codes. The resident must create a new code.', 423);
            }
            if (! $r->cash_code_hash || ! $r->cash_code_expires_at || $r->cash_code_expires_at->isPast()) {
                throw new ApiException('The code has expired or was not created. Ask the resident to create a new code.', 422);
            }
            if (! Hash::check(preg_replace('/\D/', '', $code) ?? '', $r->cash_code_hash)) {
                $tries = $r->cash_code_tries + 1;
                $locked = $tries >= (int) config('ecocycle.waste_bank.redemption.cash_code_max_tries', 5);
                $r->forceFill(['cash_code_tries' => $tries, 'cash_code_locked_at' => $locked ? now() : null])->save();

                return ['wrong' => $locked ? 'Too many wrong codes. The code is locked; the resident must create a new one.' : 'The code is not correct. '.(5 - $tries).' tries left.'];
            }

            return ['paid' => $this->markPaid($r, $manager, null)];
        });
        if (isset($result['wrong'])) {
            throw new ApiException($result['wrong'], 422);
        }
        $this->notify->redemption($result['paid']->load(['bank.user', 'center']), 'paid');

        return $result['paid'];
    }

    /** Admin: a wallet or bank transfer was sent by hand outside the app; record it with the reference. */
    public function payTransfer(WasteBankRedemption $redemption, User $admin, string $reference): WasteBankRedemption
    {
        $r = DB::transaction(function () use ($redemption, $admin, $reference) {
            $r = WasteBankRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if ($r->method === RedemptionMethod::CashAtCenter) {
                throw new ApiException('Cash is paid at the center with the resident\'s code.', 422);
            }
            if ($r->status === Status::Paid) {
                throw new ApiException('This payout was already paid.', 409);
            }
            if ($r->status !== Status::Approved) {
                throw new ApiException('Only an approved payout can be paid.', 409);
            }
            $this->assertCanPay($r, $admin);
            if (trim($reference) === '') {
                throw ValidationException::withMessages(['reference_number' => 'Enter the transfer reference number.']);
            }

            return $this->markPaid($r, $admin, mb_substr(trim(strip_tags($reference)), 0, 100));
        });
        $this->notify->redemption($r->load(['bank.user', 'center']), 'paid');

        return $r;
    }

    /** Full receiver details for permitted staff on the detail page; every opening is audited. @return array<string, mixed>|null */
    public function receiverFor(WasteBankRedemption $r, User $staff): ?array
    {
        AuditLog::record('waste_bank_receiver_viewed', $r, null, ['redemption_code' => $r->redemption_code], $staff);

        return $r->receiver_details;
    }

    /** @return list<int> */
    public function managedCenterIds(User $manager): array
    {
        return RecyclingCenter::query()->where('manager_id', $manager->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    // ------------------------------------------------------------------------------------------

    private function markPaid(WasteBankRedemption $r, User $by, ?string $reference): WasteBankRedemption
    {
        $bank = WasteBank::query()->findOrFail($r->waste_bank_id);
        $tx = $this->banks->payHeld($bank, (string) $r->amount, "Payout {$r->redemption_code} ({$r->method->label()})", ['reference_id' => $r->id, 'created_by' => $by->id]);
        $r->forceFill(['status' => Status::Paid, 'paid_by' => $by->id, 'paid_at' => now(), 'reference_number' => $reference,
            'waste_bank_transaction_id' => $tx->id, 'cash_code_hash' => null, 'cash_code_expires_at' => null])->save();
        $this->history($r, Status::Approved, Status::Paid, $by, $reference ? 'Paid. Reference recorded.' : 'Paid in cash.');

        return $r;
    }

    /** @param list<Status> $from */
    private function close(WasteBankRedemption $redemption, ?User $by, Status $to, string $reason, array $from): WasteBankRedemption
    {
        return DB::transaction(function () use ($redemption, $by, $to, $reason, $from) {
            $r = WasteBankRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if ($r->status === $to) {
                return $r; // already done: the hold is never returned twice
            }
            if (! in_array($r->status, $from, true)) {
                throw new ApiException("A request that is {$r->status->label()} cannot be {$to->value}.", 409);
            }
            $old = $r->status;
            $this->banks->release(WasteBank::query()->findOrFail($r->waste_bank_id), (string) $r->amount);
            $r->forceFill(['status' => $to, 'decided_by' => $by?->id, 'decided_at' => now(), 'reason' => mb_substr($reason, 0, 255),
                'cash_code_hash' => null, 'cash_code_expires_at' => null])->save();
            $this->history($r, $old, $to, $by, $reason);

            return $r;
        });
    }

    private function assertCanPay(WasteBankRedemption $r, User $payer): void
    {
        $this->assertNotOwnRequest($r, $payer);
        $limit = Money::parse((string) config('ecocycle.waste_bank.redemption.two_person_above', '1000.00'));
        if (Money::cmp((string) $r->amount, $limit) > 0 && (int) $r->approved_by === (int) $payer->id) {
            throw ApiException::forbidden("Above {$limit} BDT the person who approved cannot also pay. Ask a colleague.");
        }
    }

    private function assertNotOwnRequest(WasteBankRedemption $r, User $staff): void
    {
        if ((int) WasteBank::query()->whereKey($r->waste_bank_id)->value('user_id') === (int) $staff->id) {
            throw ApiException::forbidden('You cannot approve or pay your own payout request.');
        }
    }

    private function history(WasteBankRedemption $r, ?Status $old, Status $new, ?User $by, ?string $note): void
    {
        $h = new WasteBankRedemptionHistory;
        $h->forceFill(['waste_bank_redemption_id' => $r->id, 'old_status' => $old, 'new_status' => $new, 'changed_by' => $by?->id, 'note' => $note ? mb_substr($note, 0, 255) : null])->save();
    }

    /**
     * Validated receiver data and its masked form. Cash needs an active, verified center.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?int, 1: ?array<string, string>, 2: ?string}
     */
    private function receiver(RedemptionMethod $method, array $data): array
    {
        $rv = (array) ($data['receiver'] ?? []);
        if ($method === RedemptionMethod::CashAtCenter) {
            $center = RecyclingCenter::query()->whereKey((int) ($data['recycling_center_id'] ?? 0))->where('verification_status', 'verified')->first();
            if (! $center) {
                throw ValidationException::withMessages(['recycling_center_id' => 'Choose a verified recycling center for cash.']);
            }

            return [$center->id, null, null];
        }
        if ($method === RedemptionMethod::MobileWallet) {
            $provider = strtolower(trim((string) ($rv['provider'] ?? '')));
            $number = preg_replace('/\D/', '', (string) ($rv['number'] ?? '')) ?? '';
            if (! in_array($provider, ['bkash', 'nagad', 'rocket', 'upay'], true)) {
                throw ValidationException::withMessages(['receiver.provider' => 'Choose bKash, Nagad, Rocket or Upay.']);
            }
            if (! preg_match('/^01[3-9]\d{8}$/', $number)) {
                throw ValidationException::withMessages(['receiver.number' => 'Enter an 11-digit Bangladeshi mobile number, for example 01712345678.']);
            }
            $label = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'upay' => 'Upay'][$provider];

            return [null, ['provider' => $provider, 'number' => $number], "{$label} ••••".substr($number, -4)];
        }
        $bank = trim(strip_tags((string) ($rv['bank_name'] ?? '')));
        $name = trim(strip_tags((string) ($rv['account_name'] ?? '')));
        $acct = preg_replace('/\s+/', '', (string) ($rv['account_number'] ?? '')) ?? '';
        if ($bank === '' || mb_strlen($bank) > 80) {
            throw ValidationException::withMessages(['receiver.bank_name' => 'Enter the bank name.']);
        }
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['receiver.account_name' => 'Enter the account holder\'s name.']);
        }
        if (! preg_match('/^\d{6,20}$/', $acct)) {
            throw ValidationException::withMessages(['receiver.account_number' => 'Enter the account number (6 to 20 digits).']);
        }
        $branch = trim(strip_tags((string) ($rv['branch'] ?? '')));

        return [null, array_filter(['bank_name' => $bank, 'account_name' => $name, 'account_number' => $acct, 'branch' => mb_substr($branch, 0, 80)]),
            mb_substr($bank, 0, 30).' ••••'.substr($acct, -4)];
    }

    private function code(): string
    {
        do {
            $code = 'RD-'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));
        } while (WasteBankRedemption::query()->where('redemption_code', $code)->exists());

        return $code;
    }

    /** @return array<string, mixed> */
    public function present(WasteBankRedemption $r, bool $staff = false): array
    {
        $tz = $this->prices->timezone();

        return [
            'id' => $r->id,
            'redemption_code' => $r->redemption_code,
            'amount' => (string) $r->amount,
            'method' => $r->method->value,
            'method_label' => $r->method->label(),
            'center' => $r->center ? ['id' => $r->center->id, 'name' => $r->center->name] : null,
            'receiver_masked' => $r->receiver_masked,
            'status' => $r->status->value,
            'status_label' => $r->status->label(),
            'status_icon' => $r->status->icon(),
            'requested_on' => $r->requested_on?->toDateString(),
            'requested_at' => $r->created_at?->toIso8601String(),
            'approved_at' => $r->approved_at?->toIso8601String(),
            'paid_at' => $r->paid_at?->toIso8601String(),
            'expires_at' => $r->status === Status::Approved && $r->approved_at
                ? CarbonImmutable::parse($r->approved_at)->addDays((int) config('ecocycle.waste_bank.redemption.expire_after_days', 14))->setTimezone($tz)->toIso8601String() : null,
            'cash_code_expires_at' => $r->cash_code_expires_at?->toIso8601String(),
            'cash_code_locked' => $r->cash_code_locked_at !== null,
            'has_cash_code' => $r->cash_code_hash !== null && $r->cash_code_expires_at?->isFuture(),
            'reference_number' => $staff ? $r->reference_number : ($r->reference_number ? '••••'.mb_substr($r->reference_number, -4) : null),
            'reason' => $r->reason,
            'can_cancel' => $r->status === Status::Pending,
            'history' => $r->relationLoaded('histories') ? $r->histories->map(fn ($h) => [
                'status' => $h->new_status?->value, 'label' => $h->new_status?->label(), 'note' => $h->note, 'at' => $h->created_at?->toIso8601String(),
            ])->all() : null,
        ] + ($staff ? [
            'resident' => ['id' => $r->bank?->user?->id, 'name' => $r->bank?->user?->name],
            'account_code' => $r->bank?->account_code,
            'approved_by' => $r->approver ? ['id' => $r->approver->id, 'name' => $r->approver->name] : null,
            'paid_by' => $r->payer ? ['id' => $r->payer->id, 'name' => $r->payer->name] : null,
            'needs_other_payer' => Money::cmp((string) $r->amount, Money::parse((string) config('ecocycle.waste_bank.redemption.two_person_above', '1000.00'))) > 0,
        ] : []);
    }
}
