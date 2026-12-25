<?php

namespace App\Services\Moderation;

use App\Enums\ModerationActionType;
use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\ContentFlag;
use App\Models\ModerationAction;
use App\Models\ModerationAppeal;
use App\Models\TextCheckResult;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Marketplace\MarketplaceNotifier;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * STEP 20: reports and moderation for the marketplace and the reuse board.
 *
 * - One person reports the same thing once (UNIQUE flaggable + reporter).
 * - Reports from 3 different people (config), not counting accounts younger than 7 days, hide the
 *   thing until staff check it.
 * - Staff decide keep / hide / remove / warn / suspend, always with a reason (moderation_actions,
 *   never changed). The owner is told the reason, never who reported it, and can appeal once;
 *   another staff member decides the appeal when there is one (recorded when not).
 * - "Suspend" means the marketplace and the reuse board only, never the whole account; open
 *   orders can still be finished.
 */
class ModerationService
{
    public function __construct(private readonly MarketplaceNotifier $notify) {}

    public function report(User $reporter, string $type, int $id, string $reason, ?string $detail): ContentFlag
    {
        $target = ModerationTargets::find($type, $id) ?? abort(404);
        $def = ModerationTargets::get($type);
        $owner = $def['owner']($target);
        if ((int) $owner === (int) $reporter->id) {
            throw new ApiException('You cannot report your own post.', 422);
        }
        if (! in_array($reason, config('ecocycle.moderation.reasons'), true)) {
            throw new ApiException('Choose a reason.', 422);
        }
        try {
            $flag = DB::transaction(function () use ($reporter, $type, $id, $reason, $detail, $owner) {
                $f = new ContentFlag;
                $f->forceFill([
                    'flaggable_type' => $type, 'flaggable_id' => $id, 'owner_id' => $owner, 'source' => 'user', 'reason' => $reason,
                    'detail' => $detail !== null ? mb_substr(trim(strip_tags($detail)), 0, 1000) : null, 'reported_by' => $reporter->id, 'status' => 'open',
                ])->save();

                return $f;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('You already reported this. Our team will look at it.', 409);
        }
        $this->maybeAutoHide($type, $id);

        return $flag;
    }

    /** Hides a thing after reports from enough different, not-new accounts. */
    public function maybeAutoHide(string $type, int $id): bool
    {
        $minAge = now()->subDays((int) config('ecocycle.moderation.min_account_days', 7));
        $count = ContentFlag::query()->where('flaggable_type', $type)->where('flaggable_id', $id)->where('source', 'user')->where('status', 'open')
            ->whereHas('reporter', fn ($q) => $q->where('created_at', '<=', $minAge))->distinct()->count('reported_by');
        if ($count < (int) config('ecocycle.moderation.auto_hide_reports', 3)) {
            return false;
        }
        $target = ModerationTargets::find($type, $id);
        if (! $target || ($target->hidden_at ?? null)) {
            return false;
        }
        $def = ModerationTargets::get($type);
        $def['hide']($target);
        $this->notify->send(User::query()->find($def['owner']($target)), "moderation:{$type}:{$id}:auto-hidden", 'Your post is hidden for a check',
            'Several people reported it, so it is hidden until our team checks it. You will hear from us.', $this->pathFor($type, $id), 'moderation');

        return true;
    }

    /**
     * Staff decision on a reported thing (or a person: type "user").
     */
    public function decide(User $staff, string $type, int $id, ModerationActionType $action, string $reason, ?int $suspendDays = null): ModerationAction
    {
        $target = ModerationTargets::find($type, $id) ?? abort(404);
        $def = ModerationTargets::get($type);
        $owner = $def['owner']($target);
        if ((int) $owner === (int) $staff->id) {
            throw ApiException::forbidden('You cannot moderate your own post or account.');
        }
        $a = DB::transaction(function () use ($staff, $type, $id, $target, $def, $owner, $action, $reason, $suspendDays) {
            match ($action) {
                ModerationActionType::Keep => $def['unhide']($target),
                ModerationActionType::Hide => $def['hide']($target),
                ModerationActionType::Remove => $def['remove']($target),
                default => null,
            };
            $until = $action === ModerationActionType::Suspend ? now()->addDays(max(1, $suspendDays ?? (int) config('ecocycle.moderation.suspend_days_default', 14))) : null;
            $a = new ModerationAction;
            $a->forceFill(['target_type' => $type, 'target_id' => $id, 'target_user_id' => $owner, 'action' => $action, 'reason' => mb_substr($reason, 0, 255),
                'by' => $staff->id, 'until' => $until])->save();
            ContentFlag::query()->where('flaggable_type', $type)->where('flaggable_id', $id)->where('status', 'open')
                ->update(['status' => $action === ModerationActionType::Keep ? 'dismissed' : 'confirmed', 'reviewed_by' => $staff->id, 'reviewed_at' => now(), 'note' => mb_substr($reason, 0, 255)]);

            return $a;
        });
        $this->notify->moderated($a, $def['title']($target), $this->pathFor($type, $id));

        return $a;
    }

    /** Staff can also confirm or dismiss single flags (used by the rule statistics). */
    public function reviewFlag(User $staff, ContentFlag $flag, bool $confirm, ?string $note): ContentFlag
    {
        if ((int) $flag->owner_id === (int) $staff->id) {
            throw ApiException::forbidden('You cannot review flags on your own post.');
        }
        $flag->forceFill(['status' => $confirm ? 'confirmed' : 'dismissed', 'reviewed_by' => $staff->id, 'reviewed_at' => now(), 'note' => $note ? mb_substr($note, 0, 255) : null])->save();

        return $flag;
    }

    public function appeal(User $user, ModerationAction $action, string $text): ModerationAppeal
    {
        if ((int) $action->target_user_id !== (int) $user->id) {
            abort(404);
        }
        if ($action->action === ModerationActionType::Keep) {
            throw new ApiException('Nothing to appeal: your post was kept.', 422);
        }
        try {
            $ap = new ModerationAppeal;
            $ap->forceFill(['moderation_action_id' => $action->id, 'user_id' => $user->id, 'text' => mb_substr(trim(strip_tags($text)), 0, 2000)])->save();
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('You can appeal a decision once.', 409);
        }
        $this->notify->admins(PermissionSlug::MarketplaceModerate, 'New appeal', 'A user appealed a moderation decision.', '/admin/moderation?tab=appeals', "appeal:{$ap->id}");

        return $ap;
    }

    /** Another staff member decides when one exists; with only one, it is allowed and recorded. */
    public function decideAppeal(User $staff, ModerationAppeal $appeal, bool $overturn, string $note): ModerationAppeal
    {
        $ap = DB::transaction(function () use ($staff, $appeal, $overturn, $note) {
            $ap = ModerationAppeal::query()->lockForUpdate()->findOrFail($appeal->id);
            if ($ap->result !== null) {
                throw new ApiException('This appeal was already decided.', 409);
            }
            $action = ModerationAction::query()->findOrFail($ap->moderation_action_id);
            if ((int) $action->target_user_id === (int) $staff->id) {
                throw ApiException::forbidden('You cannot decide an appeal about yourself.');
            }
            $same = (int) $action->by === (int) $staff->id;
            if ($same && $this->moderatorCount() > 1) {
                throw ApiException::forbidden('Another staff member must decide this appeal.');
            }
            if ($overturn) {
                $target = ModerationTargets::find($action->target_type, $action->target_id);
                if ($target && in_array($action->action, [ModerationActionType::Hide, ModerationActionType::Remove], true)) {
                    ModerationTargets::get($action->target_type)['unhide']($target);
                }
            }
            $ap->forceFill(['result' => $overturn ? 'overturned' : 'upheld', 'decision_note' => mb_substr($note, 0, 255), 'decided_by' => $staff->id,
                'decided_by_same_staff' => $same, 'decided_at' => now()])->save();
            AuditLog::record('moderation_appeal_decided', $ap, null, ['result' => $ap->result, 'same_staff' => $same], $staff);

            return $ap;
        });
        $this->notify->send($ap->user, "appeal:{$ap->id}:decided", $overturn ? 'Your appeal was accepted' : 'Your appeal was not accepted', 'Note from our team: '.$note,
            '/dashboard/marketplace?tab=account', 'moderation');

        return $ap;
    }

    /** A marketplace suspension that is running (and not overturned on appeal). */
    public function suspendedUntil(User $user): ?CarbonInterface
    {
        $a = ModerationAction::query()->where('target_user_id', $user->id)->where('action', ModerationActionType::Suspend->value)->where('until', '>', now())
            ->whereDoesntHave('appeal', fn ($q) => $q->where('result', 'overturned'))->orderByDesc('until')->first();

        return $a?->until;
    }

    public function isSuspended(User $user): bool
    {
        return $this->suspendedUntil($user) !== null;
    }

    public function block(User $user, User $other): void
    {
        if ($user->id === $other->id) {
            throw new ApiException('You cannot block yourself.', 422);
        }
        UserBlock::query()->firstOrCreate(['blocker_id' => $user->id, 'blocked_id' => $other->id]);
    }

    public function unblock(User $user, User $other): void
    {
        UserBlock::query()->where('blocker_id', $user->id)->where('blocked_id', $other->id)->delete();
    }

    /** Either one blocked the other. */
    public function blockedBetween(int $a, int $b): bool
    {
        return UserBlock::query()->where(fn ($q) => $q->where('blocker_id', $a)->where('blocked_id', $b))
            ->orWhere(fn ($q) => $q->where('blocker_id', $b)->where('blocked_id', $a))->exists();
    }

    /**
     * The staff queue: every thing with open flags, most flags first.
     *
     * @return list<array<string, mixed>>
     */
    public function queue(?string $type = null, ?string $source = null): array
    {
        $rows = ContentFlag::query()->where('status', 'open')
            ->when($type, fn ($q) => $q->where('flaggable_type', $type))->when($source, fn ($q) => $q->where('source', $source))
            ->selectRaw('flaggable_type, flaggable_id, COUNT(*) AS flags, COUNT(DISTINCT reported_by) AS reporters, MIN(created_at) AS first_at, GROUP_CONCAT(DISTINCT reason) AS reasons, GROUP_CONCAT(DISTINCT source) AS sources')
            ->groupBy('flaggable_type', 'flaggable_id')->orderByDesc('flags')->orderBy('first_at')->limit(200)->get();

        return $rows->map(function ($r) {
            $target = ModerationTargets::find($r->flaggable_type, (int) $r->flaggable_id);
            $def = ModerationTargets::get($r->flaggable_type);

            return [
                'type' => $r->flaggable_type, 'id' => (int) $r->flaggable_id,
                'title' => $target ? $def['title']($target) : '(deleted)',
                'hidden' => (bool) ($target?->hidden_at ?? false),
                'flags' => (int) $r->flags, 'reporters' => (int) $r->reporters,
                'reasons' => array_values(array_filter(explode(',', (string) $r->reasons))),
                'sources' => array_values(array_filter(explode(',', (string) $r->sources))),
                'first_at' => $r->first_at,
            ];
        })->all();
    }

    /**
     * Everything staff need for one thing: the flags (staff see the reporter), the automatic text
     * check results, the owner's history and earlier actions.
     *
     * @return array<string, mixed>
     */
    public function detail(string $type, int $id): array
    {
        $target = ModerationTargets::find($type, $id) ?? abort(404);
        $def = ModerationTargets::get($type);
        $ownerId = $def['owner']($target);
        $owner = User::withTrashed()->find($ownerId);

        return [
            'type' => $type, 'id' => $id, 'title' => $def['title']($target), 'hidden' => (bool) ($target->hidden_at ?? false),
            'content' => app(ModerationContent::class)->present($type, $target),
            'owner' => $owner ? ['id' => $owner->id, 'name' => $owner->name, 'joined' => $owner->created_at?->toDateString(),
                'suspended_until' => $this->suspendedUntil($owner)?->toIso8601String()] : null,
            'flags' => ContentFlag::query()->where('flaggable_type', $type)->where('flaggable_id', $id)->with(['reporter:id,name,created_at', 'reviewer:id,name'])->latest('id')->get()
                ->map(fn (ContentFlag $f) => ['id' => $f->id, 'source' => $f->source, 'reason' => $f->reason, 'rule' => $f->rule, 'detail' => $f->detail, 'score' => $f->score !== null ? (string) $f->score : null,
                    'status' => $f->status, 'reporter' => $f->reporter ? ['id' => $f->reporter->id, 'name' => $f->reporter->name, 'new_account' => $f->reporter->created_at?->gt(now()->subDays((int) config('ecocycle.moderation.min_account_days', 7)))] : null,
                    'reviewer' => $f->reviewer?->name, 'note' => $f->note, 'created_at' => $f->created_at?->toIso8601String()])->all(),
            'text_checks' => TextCheckResult::query()->where('checkable_type', $type)->where('checkable_id', $id)->latest('id')->limit(10)->get()
                ->map(fn ($r) => ['decision' => $r->decision, 'points' => $r->points, 'rules' => $r->rules, 'checker' => $r->checker, 'error' => $r->error, 'at' => $r->created_at?->toIso8601String()])->all(),
            'owner_history' => $ownerId ? [
                'flags_confirmed' => ContentFlag::query()->where('owner_id', $ownerId)->where('status', 'confirmed')->count(),
                'flags_dismissed' => ContentFlag::query()->where('owner_id', $ownerId)->where('status', 'dismissed')->count(),
                'actions' => ModerationAction::query()->where('target_user_id', $ownerId)->with(['staff:id,name', 'appeal'])->latest('id')->limit(20)->get()
                    ->map(fn (ModerationAction $a) => $this->presentAction($a))->all(),
            ] : null,
            'actions' => ModerationAction::query()->where('target_type', $type)->where('target_id', $id)->with(['staff:id,name', 'appeal'])->latest('id')->get()
                ->map(fn (ModerationAction $a) => $this->presentAction($a))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentAction(ModerationAction $a, bool $forOwner = false): array
    {
        return [
            'id' => $a->id, 'target_type' => $a->target_type, 'target_id' => $a->target_id, 'action' => $a->action->value, 'action_label' => $a->action->label(),
            'reason' => $a->reason, 'until' => $a->until?->toIso8601String(), 'at' => $a->created_at?->toIso8601String(),
            'by' => $forOwner ? null : $a->staff?->name,
            'appeal' => $a->appeal ? ['id' => $a->appeal->id, 'text' => $a->appeal->text, 'result' => $a->appeal->result, 'note' => $a->appeal->decision_note,
                'same_staff' => $forOwner ? null : $a->appeal->decided_by_same_staff, 'at' => $a->appeal->created_at?->toIso8601String()] : null,
            'can_appeal' => $forOwner && ! $a->appeal && $a->action !== ModerationActionType::Keep,
        ];
    }

    private function moderatorCount(): int
    {
        return User::query()->where('status', UserStatus::Active->value)
            ->whereHas('roles.permissions', fn ($q) => $q->where('slug', PermissionSlug::MarketplaceModerate->value))->count();
    }

    private function pathFor(string $type, int $id): string
    {
        return match ($type) {
            'listing' => "/dashboard/marketplace/listings/{$id}",
            'reuse_post' => "/dashboard/reuse/{$id}",
            default => '/dashboard/marketplace',
        };
    }

    public function ownerOf(string $type, Model $target): ?int
    {
        return ModerationTargets::get($type)['owner']($target);
    }
}
