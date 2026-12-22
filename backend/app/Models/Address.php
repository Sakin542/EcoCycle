<?php

namespace App\Models;

use App\Enums\AddressType;
use Database\Factories\AddressFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A place in Bangladesh: division > district > upazila > area > street.
 * Owned by a user; also referenced by recycling centres, organisations and bins.
 */
class Address extends Model
{
    /** @use HasFactory<AddressFactory> */
    use HasFactory, SoftDeletes;

    /**
     * user_id comes from the owner relation and is_default from AddressService
     * (one default per user), so neither is mass assignable.
     */
    protected $fillable = [
        'address_type',
        'label',
        'division',
        'district',
        'upazila',
        'area',
        'street_address',
        'postal_code',
        'latitude',
        'longitude',
    ];

    protected function casts(): array
    {
        return [
            'address_type' => AddressType::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collectionRequests(): HasMany
    {
        return $this->hasMany(CollectionRequest::class);
    }

    public function wasteReports(): HasMany
    {
        return $this->hasMany(WasteReport::class);
    }

    /** e.g. "Home" or "Home · Parents' house". */
    protected function displayLabel(): Attribute
    {
        return Attribute::get(fn () => trim(($this->address_type?->label() ?? 'Address').($this->label ? ' · '.$this->label : '')));
    }

    /** One line for emails and lists: "House 12, Road 5, Dhanmondi, Dhaka 1205". */
    protected function formatted(): Attribute
    {
        return Attribute::get(fn () => trim(implode(', ', array_filter([
            $this->street_address,
            $this->area,
            $this->upazila,
            $this->district,
        ])).($this->postal_code ? ' '.$this->postal_code : '')));
    }

    /** @param Builder<Address> $query */
    public function scopeDefault(Builder $query): void
    {
        $query->where('is_default', true);
    }

    /** @param Builder<Address> $query */
    public function scopeInDistrict(Builder $query, string $district): void
    {
        $query->where('district', $district);
    }
}
