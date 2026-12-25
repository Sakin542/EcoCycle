<?php

namespace App\Services\WasteBank;

use App\Enums\MaterialPriceStatus;
use App\Enums\NotificationType;
use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Models\MaterialPrice;
use App\Models\Notification;
use App\Models\User;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankStatement;
use App\Notifications\RedemptionPaidMail;

/**
 * STEP 19: in-app messages for the waste bank. Each is sent once (a dedupe key per record and
 * event) and arrives live on users.{id} (NotificationCreated). Receiver details (wallet or bank
 * numbers) never appear in a message. The only email is "redemption paid", also without them.
 */
class WasteBankNotifier
{
    private static bool $quiet = false;

    /** Runs `$fn` without sending any message (the development seeder runs on every start). */
    public static function quietly(callable $fn): mixed
    {
        $was = self::$quiet;
        self::$quiet = true;
        try {
            return $fn();
        } finally {
            self::$quiet = $was;
        }
    }

    // ------------------------------------------------------------------ prices

    public function priceSuggested(MaterialPrice $p): void
    {
        $this->admins(PermissionSlug::MaterialPricesManage, "Price suggestion: {$this->material($p)}",
            ($p->center?->name ?? 'A center')." suggests {$p->price_per_kg} BDT/kg for grade {$p->grade} from {$p->starts_on->toDateString()}.",
            '/admin/material-prices?tab=suggestions', "price-suggested:{$p->id}");
    }

    public function priceDecided(MaterialPrice $p): void
    {
        if ($p->source !== 'suggestion') {
            return;
        }
        $ok = $p->status === MaterialPriceStatus::Active;
        $this->send(User::query()->find($p->created_by), $ok ? "Price approved: {$this->material($p)}" : "Price not approved: {$this->material($p)}",
            $ok ? "{$p->price_per_kg} BDT/kg for grade {$p->grade} applies from {$p->starts_on->toDateString()}." : 'Reason: '.($p->note ?: 'not given'),
            '/manage/price-suggestions', "price-decided:{$p->id}", 'material_price');
    }

    // ------------------------------------------------------------------ deposits

    public function depositCredited(WasteBankDeposit $d): void
    {
        $this->send($d->bank?->user, "{$d->total_value} BDT added to your waste bank",
            "{$d->deposit_code}: {$d->total_weight_kg} kg accepted at ".($d->center?->name ?? 'the center').($d->points > 0 ? ", plus {$d->points} points." : '.'),
            "/dashboard/waste-bank/deposits/{$d->id}", "deposit:{$d->id}:credited", 'waste_bank_deposit');
    }

    public function depositWaiting(WasteBankDeposit $d, string $why): void
    {
        $this->send($d->bank?->user, "{$d->deposit_code} is being checked",
            $why === 'price' ? 'The price for one of your materials is not set yet. Your money is added as soon as it is.'
                : 'Large deposits are checked by an admin before the money is added.',
            "/dashboard/waste-bank/deposits/{$d->id}", "deposit:{$d->id}:waiting:{$why}", 'waste_bank_deposit');
        $this->admins(PermissionSlug::WasteBankManage, $why === 'price' ? "No price for {$d->deposit_code}" : "Review {$d->deposit_code}",
            $why === 'price' ? 'Missing price: '.collect($d->missing_prices ?? [])->map(fn ($m) => "{$m['material']} grade {$m['grade']} on {$d->received_on->toDateString()}")->implode('; ').'. Add the price and the deposit is calculated again.'
                : "{$d->total_value} BDT is above the review limit.",
            $why === 'price' ? '/admin/material-prices' : '/admin/waste-bank?tab=review', "deposit:{$d->id}:admin:{$why}");
    }

    public function depositRejected(WasteBankDeposit $d): void
    {
        $this->send($d->bank?->user, "{$d->deposit_code} was not credited", 'Reason: '.($d->reason ?: 'not given'),
            "/dashboard/waste-bank/deposits/{$d->id}", "deposit:{$d->id}:rejected", 'waste_bank_deposit');
    }

    public function correction(WasteBankCorrection $c): void
    {
        $d = $c->deposit;
        $up = ! str_starts_with((string) $c->value_change, '-');
        $this->send($d?->bank?->user, "Correction to {$d?->deposit_code}",
            ($up ? "{$c->value_change} BDT added" : ltrim((string) $c->value_change, '-').' BDT taken back')." after the center corrected a weight or grade. Reason: {$c->reason}",
            "/dashboard/waste-bank/deposits/{$c->waste_bank_deposit_id}", "correction:{$c->id}:{$c->status->value}", 'waste_bank_correction');
        if ($c->status->value === 'waiting') {
            $this->admins(PermissionSlug::WasteBankManage, "Correction waiting: {$d?->deposit_code}",
                'The resident already spent the money, so the correction was not taken from the balance. Decide what to do.',
                '/admin/waste-bank?tab=corrections', "correction:{$c->id}:admin");
        }
    }

    // ------------------------------------------------------------------ redemptions

    public function redemption(WasteBankRedemption $r, string $event): void
    {
        $amount = "{$r->amount} BDT";
        [$title, $message] = match ($event) {
            'approved' => ["Payout {$r->redemption_code} approved", $r->method->value === 'cash_at_center'
                ? "Open the request to see your cash code, then collect {$amount} at ".($r->center?->name ?? 'the center').'.'
                : "{$amount} will be sent to {$r->receiver_masked}. You get another message when it is paid."],
            'paid' => ["Payout {$r->redemption_code} paid", "{$amount} was paid".($r->method->value === 'cash_at_center' ? ' in cash.' : " to {$r->receiver_masked}.")],
            'rejected' => ["Payout {$r->redemption_code} rejected", 'The amount is available again. Reason: '.($r->reason ?: 'not given')],
            'expired' => ["Payout {$r->redemption_code} expired", "It was not collected in time. {$amount} is available again."],
            default => ["Payout {$r->redemption_code}", $r->status->label()],
        };
        $user = $r->bank?->user;
        $this->send($user, $title, $message, "/dashboard/waste-bank?redemption={$r->id}", "redemption:{$r->id}:{$event}", 'waste_bank_redemption');
        if (! self::$quiet && $event === 'paid' && $user && $user->isActive() && $user->email_verified_at && ! $this->mailed($user, "redemption:{$r->id}:paid:mail")) {
            $user->notify(new RedemptionPaidMail($r->redemption_code, (string) $r->amount, $r->method->label(), $r->paid_at));
            $this->markMailed($user, "redemption:{$r->id}:paid:mail");
        }
    }

    public function redemptionRequested(WasteBankRedemption $r): void
    {
        $this->admins(PermissionSlug::WasteBankManage, "Payout request {$r->redemption_code}", "{$r->amount} BDT by {$r->method->label()}.",
            '/admin/waste-bank?tab=redemptions', "redemption:{$r->id}:admin");
    }

    // ------------------------------------------------------------------ statements and checks

    public function statementReady(WasteBankStatement $s): void
    {
        $this->send($s->bank?->user, "Statement for {$s->month} is ready", 'Open the waste bank page to download it (you need to be signed in).',
            '/dashboard/waste-bank?tab=statements', "statement:{$s->id}:ready", 'waste_bank_statement');
    }

    /** @param list<string> $problems */
    public function checkFailed(string $title, array $problems, string $key): void
    {
        $this->admins(PermissionSlug::WasteBankManage, $title, implode(' ', array_slice($problems, 0, 5)).(count($problems) > 5 ? ' (and '.(count($problems) - 5).' more)' : ''),
            '/admin/waste-bank?tab=check', $key);
    }

    // ------------------------------------------------------------------ helpers

    private function material(MaterialPrice $p): string
    {
        return trim(($p->category?->name ?? 'Material').($p->item ? ' · '.$p->item->name : ''));
    }

    private function admins(PermissionSlug $permission, string $title, string $message, string $path, string $key): void
    {
        User::query()->where('status', UserStatus::Active->value)
            ->whereHas('roles.permissions', fn ($q) => $q->where('slug', $permission->value))
            ->get()->each(fn (User $u) => $this->send($u, $title, $message, $path, $key, 'waste_bank_admin'));
    }

    private function send(?User $user, string $title, string $message, string $path, string $key, string $event): void
    {
        if (self::$quiet || ! $user || ! $user->isActive() || Notification::query()->where('user_id', $user->id)->where('data->dedupe_key', $key)->exists()) {
            return;
        }
        $user->appNotifications()->create(['title' => mb_substr($title, 0, 255), 'message' => mb_substr($message, 0, 1000), 'type' => NotificationType::System,
            'data' => ['event' => $event, 'dedupe_key' => $key, 'path' => $path]]);
    }

    /** Emails are deduped with a hidden marker so a retry never sends twice. */
    private function mailed(User $user, string $key): bool
    {
        return cache()->has("wb-mail:{$user->id}:{$key}") || Notification::query()->where('user_id', $user->id)->where('data->mail_key', $key)->exists();
    }

    private function markMailed(User $user, string $key): void
    {
        cache()->forever("wb-mail:{$user->id}:{$key}", true);
        Notification::query()->where('user_id', $user->id)->where('data->dedupe_key', str_replace(':mail', '', $key))
            ->get()->each(fn (Notification $n) => $n->forceFill(['data' => ($n->data ?? []) + ['mail_key' => $key]])->save());
    }
}
