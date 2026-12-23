<?php

namespace App\Services;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectorAvailability;
use App\Enums\NotificationType;
use App\Enums\RoleSlug;
use App\Enums\VerificationStatus;
use App\Models\CleanupAssignment;
use App\Models\Collector;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Collector registration, profiles and verification (STEP 11).
 *
 * Staff register an existing active, email-verified user as a collector; the profile
 * starts pending. Verifying gives the user the collection_agent role; rejecting needs a
 * reason, removes that role (falling back to resident when no role is left) and is
 * blocked while the collector still has open pickups or cleanup jobs. Every role change
 * goes through UserPolicy::assignRoles, so nobody changes their own role or manages a
 * user at or above their own level. Collector rows are audited (RecordsAudit).
 */
class CollectorService
{
    public function __construct(private readonly RoleService $roles) {}

    // ---------------------------------------------------------------- queries

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = Collector::query()->with(['user.roles', 'verifier'])->withCount('openCollections');

        if ($search = $filters['search'] ?? null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('employee_code', 'like', $like)->orWhere('service_area', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)));
        }
        foreach (['verification_status', 'availability_status'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if ($area = $filters['service_area'] ?? null) {
            $query->where('service_area', 'like', '%'.addcslashes($area, '%_\\').'%');
        }

        return $query->orderByRaw("FIELD(verification_status, 'pending') DESC")->orderBy('employee_code')
            ->paginate((int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page')));
    }

    /**
     * Users who can be registered: active, email verified, no collector profile yet (also
     * not a deleted one), and below the actor's own level.
     *
     * @return Collection<int, User>
     */
    public function candidates(User $actor, ?string $search = null): Collection
    {
        return User::query()
            ->where('status', 'active')
            ->whereNotNull('email_verified_at')
            ->whereKeyNot($actor->id)
            ->whereDoesntHave('collector', fn ($q) => $q->withTrashed())
            ->when($search, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('email', 'like', '%'.addcslashes($s, '%_\\').'%')))
            ->with('roles')
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->filter(fn (User $u) => $actor->isSuperAdmin() || $u->highestRoleLevel() < $actor->highestRoleLevel())
            ->values();
    }

    public function loadDetail(Collector $collector): Collector
    {
        return $collector->load(['user.roles', 'verifier', 'vehicles' => fn ($q) => $q->wherePivotNull('released_at')])->loadCount('openCollections');
    }

    // ------------------------------------------------------------------ staff

    /** @param array<string, mixed> $data validated StoreCollectorRequest data */
    public function register(User $actor, array $data): Collector
    {
        $user = User::query()->findOrFail($data['user_id']);
        if ($user->is($actor)) {
            throw ValidationException::withMessages(['user_id' => 'You cannot register yourself as a collector.']);
        }
        if (! $user->isActive() || $user->email_verified_at === null) {
            throw ValidationException::withMessages(['user_id' => 'Only active users with a verified email can become collectors.']);
        }
        if (Collector::withTrashed()->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'This user already has a collector profile.']);
        }
        // Fail now rather than at verification if the actor could never grant this user the role.
        Gate::forUser($actor)->authorize('assignRoles', [$user, collect([$this->role(RoleSlug::CollectionAgent)])]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($user, $data) {
                    $collector = new Collector([
                        'employee_code' => $data['employee_code'] ?? $this->nextEmployeeCode(),
                        'joining_date' => $data['joining_date'] ?? now(config('ecocycle.collection.timezone'))->toDateString(),
                        'service_area' => $data['service_area'] ?? null,
                        'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
                        'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
                        'staff_notes' => $data['staff_notes'] ?? null,
                        'availability_status' => CollectorAvailability::OffDuty,
                    ]);
                    $collector->forceFill(['user_id' => $user->id, 'verification_status' => VerificationStatus::Pending])->save();

                    return $collector;
                });
            } catch (UniqueConstraintViolationException $e) {
                // Two registrations took the same generated code at once: try the next one.
                if (! empty($data['employee_code'])) {
                    throw ValidationException::withMessages(['employee_code' => 'This employee code is already used.']);
                }
                if ($attempt === 2) {
                    throw $e;
                }
            }
        }

        throw new \LogicException('unreachable');
    }

    /** @param array<string, mixed> $data validated UpdateCollectorRequest data */
    public function update(Collector $collector, array $data): Collector
    {
        $collector->fill(array_intersect_key($data, array_flip([
            'employee_code', 'joining_date', 'service_area', 'emergency_contact_name', 'emergency_contact_phone', 'staff_notes', 'availability_status',
        ])))->save();

        return $collector->refresh();
    }

    /**
     * Verify or reject a collector. Verified adds the collection_agent role; rejected
     * removes it (resident when nothing is left). Rejection needs a note and is refused
     * while the collector has open pickups or cleanup jobs.
     */
    public function decide(Collector $collector, User $actor, VerificationStatus $decision, ?string $note): Collector
    {
        if ($decision === VerificationStatus::Pending) {
            throw ValidationException::withMessages(['decision' => 'Choose verified or rejected.']);
        }
        if ($decision === VerificationStatus::Rejected && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Give a reason for rejecting this collector.']);
        }

        $collector = DB::transaction(function () use ($collector, $actor, $decision, $note) {
            $collector = Collector::query()->with('user.roles')->lockForUpdate()->findOrFail($collector->id);
            $user = $collector->user;
            if ($collector->verification_status === $decision) {
                throw ValidationException::withMessages(['decision' => "This collector is already {$decision->value}."]);
            }

            $agent = $this->role(RoleSlug::CollectionAgent);
            if ($decision === VerificationStatus::Verified) {
                $roles = $user->roles->push($agent)->unique('id')->values();
                Gate::forUser($actor)->authorize('assignRoles', [$user, collect([$agent])]);
            } else {
                $open = $this->openWork($collector);
                if ($open) {
                    throw ValidationException::withMessages(['decision' => "This collector still has {$open}. Reassign or finish them first."]);
                }
                $roles = $user->roles->reject(fn (Role $r) => $r->id === $agent->id)->values();
                if ($roles->isEmpty()) {
                    $roles = Role::query()->where('slug', RoleSlug::Resident->value)->get();
                }
                Gate::forUser($actor)->authorize('assignRoles', [$user, $roles]);
            }

            $collector->forceFill([
                'verification_status' => $decision,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'verification_note' => $note ?: null,
                // A rejected collector can't be on duty.
                'availability_status' => $decision === VerificationStatus::Rejected ? CollectorAvailability::OffDuty : $collector->availability_status,
            ])->save();
            $this->roles->sync($user, $roles);

            return $collector;
        });

        $collector->user->appNotifications()->create([
            'title' => $decision === VerificationStatus::Verified ? 'You are now an EcoCycle collector' : 'Collector registration not approved',
            'message' => $decision === VerificationStatus::Verified
                ? 'Your collector profile is verified. Set yourself available to start receiving pickups.'
                : 'Your collector registration was not approved.'.($note ? " Reason: {$note}" : ''),
            'type' => NotificationType::System,
            'data' => ['event' => 'collector_'.$decision->value, 'collector_id' => $collector->id, 'path' => '/collector/pickups'],
        ]);

        return $collector->refresh();
    }

    // -------------------------------------------------------------- collector

    /** @param array{availability_status?: string, emergency_contact_name?: ?string, emergency_contact_phone?: ?string} $data */
    public function updateOwn(Collector $collector, array $data): Collector
    {
        if (isset($data['availability_status']) && $collector->verification_status !== VerificationStatus::Verified
            && in_array($data['availability_status'], [CollectorAvailability::Available->value, CollectorAvailability::OnDuty->value], true)) {
            throw ValidationException::withMessages(['availability_status' => 'Your profile must be verified before you can take pickups.']);
        }
        $collector->fill(array_intersect_key($data, array_flip(['availability_status', 'emergency_contact_name', 'emergency_contact_phone'])))->save();

        return $collector->refresh();
    }

    // -------------------------------------------------------------- helpers

    /** "EMP-0007" after the highest existing EMP-#### code (deleted profiles included). */
    public function nextEmployeeCode(): string
    {
        $max = Collector::withTrashed()->where('employee_code', 'like', 'EMP-%')->pluck('employee_code')
            ->map(fn ($c) => (int) preg_replace('/\D/', '', $c))->max() ?? 0;

        return sprintf('EMP-%04d', $max + 1);
    }

    /** Describes open work blocking a rejection, or null. */
    private function openWork(Collector $collector): ?string
    {
        $pickups = $collector->collections()->whereIn('collection_status', CollectionStatus::activeValues())->count();
        $cleanups = CleanupAssignment::query()->where('collector_id', $collector->user_id)
            ->whereIn('status', [CleanupAssignmentStatus::Assigned->value, CleanupAssignmentStatus::Scheduled->value, CleanupAssignmentStatus::InProgress->value])
            ->count();

        $parts = array_filter([
            $pickups ? "{$pickups} open pickup".($pickups > 1 ? 's' : '') : null,
            $cleanups ? "{$cleanups} open cleanup job".($cleanups > 1 ? 's' : '') : null,
        ]);

        return $parts ? implode(' and ', $parts) : null;
    }

    private function role(RoleSlug $slug): Role
    {
        return Role::query()->where('slug', $slug->value)->firstOrFail();
    }
}
