<?php

namespace App\Models;

use App\Enums\OrganizationType;
use App\Enums\RecordStatus;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /** status is set by administrators. */
    protected $fillable = [
        'name',
        'organization_type',
        'registration_number',
        'contact_person',
        'email',
        'phone',
        'address_id',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'organization_type' => OrganizationType::class,
            'status' => RecordStatus::class,
        ];
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    public function cleanupEvents(): HasMany
    {
        return $this->hasMany(CleanupEvent::class);
    }

    /** Members, through organization_users (pivot: role, joined_at). */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_users')
            ->withPivot(['role', 'joined_at'])
            ->withTimestamps();
    }

    /** @param Builder<Organization> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', RecordStatus::Active->value);
    }
}
