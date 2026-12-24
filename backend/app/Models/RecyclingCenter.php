<?php

namespace App\Models;

use App\Enums\CenterOperatingStatus;
use App\Enums\CenterVerificationStatus;
use App\Enums\RecordStatus;
use App\Enums\ReviewStatus;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\RecyclingCenterFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A recycling centre. STEP 17: its own location (division … street, latitude / longitude;
 * address_id is a legacy link to the manager's profile address and is never shown or changed),
 * license, operating status, capacity, verification, materials, hours and reviews.
 *
 * `status` is the account (active / inactive / suspended); `operating_status` is whether it takes
 * waste. A center a manager applied for stays hidden until an admin verifies it. Status,
 * verification, manager, code and files are set by RecyclingCenterService, not mass assignment.
 */
class RecyclingCenter extends Model
{
    /** @use HasFactory<RecyclingCenterFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'registration_number',
        'license_number',
        'license_expires_on',
        'address_id',
        'division',
        'district',
        'upazila',
        'area',
        'street_address',
        'contact_person',
        'phone',
        'email',
        'website',
        'latitude',
        'longitude',
        'processing_capacity',
        'storage_capacity_kg',
    ];

    protected $attributes = [
        'status' => 'active',
        'operating_status' => 'open',
        'verification_status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
            'operating_status' => CenterOperatingStatus::class,
            'verification_status' => CenterVerificationStatus::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'processing_capacity' => 'decimal:2',
            'storage_capacity_kg' => 'decimal:2',
            'license_expires_on' => 'date',
            'license_warned_for' => 'date',
            'reopens_on' => 'date',
            'verified_at' => 'datetime',
            'pending_changes' => 'array',
            'pending_changes_at' => 'datetime',
        ];
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    /** The Recycling Center Manager responsible for this centre. */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed();
    }

    public function recyclingTransactions(): HasMany
    {
        return $this->hasMany(RecyclingTransaction::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(RecyclingCenterMaterial::class);
    }

    public function hours(): HasMany
    {
        return $this->hasMany(RecyclingCenterHour::class)->orderBy('weekday')->orderBy('opens_at');
    }

    public function specialHours(): HasMany
    {
        return $this->hasMany(RecyclingCenterSpecialHour::class)->orderBy('date');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(RecyclingCenterReview::class);
    }

    public function publishedReviews(): HasMany
    {
        return $this->hasMany(RecyclingCenterReview::class)->where('status', ReviewStatus::Published->value);
    }

    /** @param Builder<RecyclingCenter> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', RecordStatus::Active->value);
    }

    /**
     * What residents may see: verified, active account, not archived.
     *
     * @param  Builder<RecyclingCenter>  $query
     */
    public function scopePublicVisible(Builder $query): void
    {
        $query->where('status', RecordStatus::Active->value)->where('verification_status', CenterVerificationStatus::Verified->value);
    }

    public function isPublic(): bool
    {
        return ! $this->trashed() && $this->status === RecordStatus::Active && $this->verification_status === CenterVerificationStatus::Verified;
    }

    /** "Plot 18, Tejgaon I/A, Tejgaon, Dhaka". */
    public function locationText(): string
    {
        return implode(', ', array_filter([$this->street_address, $this->area, $this->upazila, $this->district]));
    }
}
