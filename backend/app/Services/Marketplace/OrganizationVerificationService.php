<?php

namespace App\Services\Marketplace;

use App\Enums\OrganizationMemberRole;
use App\Enums\OrganizationType;
use App\Enums\OrgVerificationStatus;
use App\Enums\PermissionSlug;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationVerification;
use App\Models\User;
use App\Notifications\WorkflowUpdateNotification;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * STEP 20 Part A: verified recyclers and NGOs.
 *
 * - A user applies for a new organization (and becomes its owner) or for one they own or
 *   administer. Existing organizations are never verified automatically.
 * - An admin approves (valid for verification_years) or rejects with a reason, or revokes.
 * - Changing the name, the registration number or the documents ends the current approval: a new
 *   check is needed before the badge comes back.
 * - 30 days before expiry the owners are warned; after expiry they can finish open orders but
 *   cannot buy or accept donations (MarketplaceAccess checks a VALID verification every time).
 * - The badge is calculated from a valid verification, never typed by hand.
 */
class OrganizationVerificationService
{
    public const DISK = 'local';

    public function __construct(private readonly MarketplaceAccess $access, private readonly MarketplaceNotifier $notify) {}

    /**
     * @param  array<string, mixed>  $data  organization_id | (name, type, registration_number, email, phone, description), license_number, materials, service_area
     * @param  list<UploadedFile>  $documents
     */
    public function apply(User $user, array $data, array $documents): OrganizationVerification
    {
        $type = OrganizationType::from($data['type']);
        if (! in_array($type, [OrganizationType::Recycler, OrganizationType::Ngo], true)) {
            throw ValidationException::withMessages(['type' => 'Only recyclers and NGOs are verified here.']);
        }
        if (! $documents) {
            throw ValidationException::withMessages(['documents' => 'Add your license or registration document.']);
        }

        $v = DB::transaction(function () use ($user, $data, $type) {
            if (! empty($data['organization_id'])) {
                $org = Organization::query()->lockForUpdate()->findOrFail((int) $data['organization_id']);
                abort_unless($this->access->canAct($user, $org), 404);
                if ($org->organization_type !== $type) {
                    throw ValidationException::withMessages(['type' => 'This organization is registered as '.$org->organization_type->value.'.']);
                }
            } else {
                $org = new Organization([
                    'name' => trim(strip_tags((string) $data['name'])), 'organization_type' => $type->value,
                    'registration_number' => $data['registration_number'] ?? null, 'contact_person' => $user->name,
                    'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'description' => isset($data['description']) ? strip_tags((string) $data['description']) : null,
                ]);
                $org->save();
                $org->members()->attach($user->id, ['role' => OrganizationMemberRole::Owner->value, 'joined_at' => now()]);
            }
            if (OrganizationVerification::query()->where('organization_id', $org->id)->where('status', OrgVerificationStatus::Pending->value)->lockForUpdate()->exists()) {
                throw new ApiException('A check for this organization is already waiting.', 409);
            }
            $v = new OrganizationVerification;
            $v->forceFill([
                'organization_id' => $org->id, 'type' => $type, 'license_number' => trim((string) $data['license_number']),
                'materials' => $type === OrganizationType::Recycler ? array_values(array_map('intval', (array) ($data['materials'] ?? []))) : null,
                'service_area' => isset($data['service_area']) ? mb_substr(strip_tags((string) $data['service_area']), 0, 255) : null,
                'status' => OrgVerificationStatus::Pending, 'applied_by' => $user->id,
            ])->save();

            return $v;
        });
        $v->forceFill(['documents' => $this->store($v, $documents)])->save();
        $this->notify->admins(PermissionSlug::OrganizationsVerify, 'Verification to check', "{$v->organization->name} applied as {$type->value}.", '/admin/marketplace', "verification:{$v->id}:applied");

        return $v->refresh();
    }

    public function approve(User $admin, OrganizationVerification $v, ?string $expiresOn = null): OrganizationVerification
    {
        $v = DB::transaction(function () use ($admin, $v, $expiresOn) {
            $v = OrganizationVerification::query()->lockForUpdate()->findOrFail($v->id);
            $this->assertNotOwn($admin, $v);
            if ($v->status !== OrgVerificationStatus::Pending) {
                throw new ApiException('Only a waiting check can be approved.', 409);
            }
            // The newest approval is the one that counts; older ones end.
            OrganizationVerification::query()->where('organization_id', $v->organization_id)->where('status', OrgVerificationStatus::Approved->value)
                ->update(['status' => OrgVerificationStatus::Revoked->value, 'reason' => 'Replaced by a newer check.', 'updated_at' => now()]);
            $until = $expiresOn ?: CarbonImmutable::now(config('ecocycle.marketplace.timezone'))->addYears((int) config('ecocycle.marketplace.verification_years', 1))->toDateString();
            $v->forceFill(['status' => OrgVerificationStatus::Approved, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'reason' => null, 'expires_on' => $until, 'expiry_warned_at' => null])->save();

            return $v;
        });
        $this->tell($v, true);

        return $v;
    }

    public function reject(User $admin, OrganizationVerification $v, string $reason): OrganizationVerification
    {
        $v = DB::transaction(function () use ($admin, $v, $reason) {
            $v = OrganizationVerification::query()->lockForUpdate()->findOrFail($v->id);
            $this->assertNotOwn($admin, $v);
            if ($v->status !== OrgVerificationStatus::Pending) {
                throw new ApiException('Only a waiting check can be rejected.', 409);
            }
            $v->forceFill(['status' => OrgVerificationStatus::Rejected, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'reason' => mb_substr($reason, 0, 255)])->save();

            return $v;
        });
        $this->tell($v, false);

        return $v;
    }

    public function revoke(User $admin, OrganizationVerification $v, string $reason): OrganizationVerification
    {
        $this->assertNotOwn($admin, $v);
        if ($v->status !== OrgVerificationStatus::Approved) {
            throw new ApiException('Only an approved verification can be withdrawn.', 409);
        }
        $v->forceFill(['status' => OrgVerificationStatus::Revoked, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'reason' => mb_substr($reason, 0, 255)])->save();
        $this->tell($v, false, 'withdrawn');

        return $v;
    }

    /**
     * The owner changes the organization. A new name, registration number or documents end the
     * current approval and start a new check (with the same materials and area).
     *
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $documents
     */
    public function updateOrganization(User $user, Organization $org, array $data, array $documents = []): ?OrganizationVerification
    {
        abort_unless($this->access->canAct($user, $org), 404);
        $changesIdentity = (isset($data['name']) && trim((string) $data['name']) !== $org->name)
            || (array_key_exists('registration_number', $data) && $data['registration_number'] !== $org->registration_number)
            || $documents;
        $org->fill(array_intersect_key($data, array_flip(['name', 'registration_number', 'contact_person', 'email', 'phone', 'description'])))->save();
        if (! $changesIdentity) {
            return null;
        }
        $current = OrganizationVerification::query()->where('organization_id', $org->id)->whereIn('status', [OrgVerificationStatus::Approved->value, OrgVerificationStatus::Pending->value])->latest('id')->first();
        if (! $current) {
            return null;
        }
        if ($current->status === OrgVerificationStatus::Approved) {
            $current->forceFill(['status' => OrgVerificationStatus::Revoked, 'reason' => 'The organization details changed: a new check is needed.'])->save();
        } else {
            $current->forceFill(['status' => OrgVerificationStatus::Revoked, 'reason' => 'Replaced by a new application after a change.'])->save();
        }
        $v = new OrganizationVerification;
        $v->forceFill(['organization_id' => $org->id, 'type' => $current->type, 'license_number' => $data['license_number'] ?? $current->license_number,
            'materials' => $current->materials, 'service_area' => $current->service_area, 'documents' => $documents ? [] : $current->documents,
            'status' => OrgVerificationStatus::Pending, 'applied_by' => $user->id])->save();
        if ($documents) {
            $v->forceFill(['documents' => $this->store($v, $documents)])->save();
        }
        $this->notify->admins(PermissionSlug::OrganizationsVerify, 'Verification to check again', "{$org->name} changed its details.", '/admin/marketplace', "verification:{$v->id}:applied");

        return $v;
    }

    /** Daily: warn 30 days ahead, then expire. Running twice changes nothing. @return array{warned: int, expired: int} */
    public function expireDue(): array
    {
        $today = CarbonImmutable::now(config('ecocycle.marketplace.timezone'))->toDateString();
        $warnBy = CarbonImmutable::parse($today)->addDays((int) config('ecocycle.marketplace.verification_warn_days', 30))->toDateString();
        $warned = 0;
        $expired = 0;
        OrganizationVerification::query()->where('status', OrgVerificationStatus::Approved->value)->whereNotNull('expires_on')->whereDate('expires_on', '<', $today)->get()
            ->each(function (OrganizationVerification $v) use (&$expired) {
                $v->forceFill(['status' => OrgVerificationStatus::Expired])->save();
                $this->owners($v)->each(fn (User $u) => $this->notify->send($u, "verification:{$v->id}:expired", 'Verification expired',
                    "{$v->organization->name}: you can finish open orders, but cannot buy or accept donations until it is checked again.", '/dashboard/marketplace/organization', 'verification'));
                $expired++;
            });
        OrganizationVerification::query()->where('status', OrgVerificationStatus::Approved->value)->whereNull('expiry_warned_at')
            ->whereDate('expires_on', '<=', $warnBy)->whereDate('expires_on', '>=', $today)->get()
            ->each(function (OrganizationVerification $v) use (&$warned) {
                $this->owners($v)->each(fn (User $u) => $this->notify->send($u, "verification:{$v->id}:warn", 'Verification ends soon',
                    "{$v->organization->name}: the verification ends on {$v->expires_on->format('j M Y')}. Apply again in time.", '/dashboard/marketplace/organization', 'verification'));
                $v->forceFill(['expiry_warned_at' => now()])->save();
                $warned++;
            });

        return ['warned' => $warned, 'expired' => $expired];
    }

    /** Temporary links to the private documents (admins only). @return list<array{name: string, url: string}> */
    public function documentLinks(OrganizationVerification $v): array
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::DISK);

        return collect($v->documents ?? [])->filter(fn ($p) => $disk->exists($p))
            ->map(fn ($p) => ['name' => basename($p), 'url' => $disk->temporaryUrl($p, now()->addMinutes(10))])->values()->all();
    }

    /** @param list<UploadedFile> $documents @return list<string> */
    private function store(OrganizationVerification $v, array $documents): array
    {
        $paths = [];
        foreach (array_slice($documents, 0, (int) config('ecocycle.marketplace.max_documents', 4)) as $file) {
            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
            $paths[] = $file->storeAs("organizations/verifications/{$v->id}", Str::random(24).'.'.$ext, self::DISK);
        }

        return $paths;
    }

    private function assertNotOwn(User $admin, OrganizationVerification $v): void
    {
        $org = Organization::withTrashed()->findOrFail($v->organization_id);
        if ($org->members()->where('users.id', $admin->id)->exists()) {
            throw ApiException::forbidden('You cannot check an organization you belong to.');
        }
    }

    /** @return Collection<int, User> */
    private function owners(OrganizationVerification $v)
    {
        return Organization::withTrashed()->findOrFail($v->organization_id)->members()
            ->wherePivotIn('role', [OrganizationMemberRole::Owner->value, OrganizationMemberRole::Admin->value])->get();
    }

    private function tell(OrganizationVerification $v, bool $ok, string $verb = 'rejected'): void
    {
        $name = $v->organization?->name ?? 'Your organization';
        foreach ($this->owners($v) as $u) {
            $this->notify->send($u, "verification:{$v->id}:".($ok ? 'approved' : $verb), $ok ? "{$name} is verified" : "{$name}: verification {$verb}",
                $ok ? 'The verified badge shows until '.$v->expires_on?->format('j M Y').'.' : 'Reason: '.($v->reason ?: 'not given'), '/dashboard/marketplace/organization', 'verification');
            if ($u->email_verified_at && $u->isActive()) {
                rescue(fn () => $u->notify(new WorkflowUpdateNotification('verification_'.($ok ? 'approved' : $verb), $ok ? 'Verification approved' : "Verification {$verb}",
                    $ok ? "{$name} is now a verified ".$v->type->value.'.' : "the verification of {$name} was {$verb}.", 'VER-'.$v->id, $name, '/dashboard/marketplace/organization',
                    $ok ? null : $v->reason, $ok ? ['Valid until' => (string) $v->expires_on?->format('j M Y')] : [], 'Open the marketplace')));
            }
        }
        AuditLog::record('organization_verification_'.$v->status->value, $v, null, ['reason' => $v->reason], auth()->user());
    }
}
