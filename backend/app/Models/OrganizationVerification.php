<?php

namespace App\Models;

use App\Enums\OrganizationType;
use App\Enums\OrgVerificationStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * STEP 20: a recycler or NGO verification. The badge is CALCULATED from a valid (approved, not
 * expired) verification; nobody types it. Documents are private paths (hidden from JSON).
 */
class OrganizationVerification extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    protected $hidden = ['documents'];

    protected function casts(): array
    {
        return [
            'type' => OrganizationType::class,
            'status' => OrgVerificationStatus::class,
            'documents' => 'array',
            'materials' => 'array',
            'reviewed_at' => 'datetime',
            'expires_on' => 'date',
            'expiry_warned_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /** Approved and not past its expiry date (Dhaka day). */
    public function isValid(): bool
    {
        return $this->status === OrgVerificationStatus::Approved
            && (! $this->expires_on || $this->expires_on->toDateString() >= now(config('ecocycle.marketplace.timezone'))->toDateString());
    }
}
