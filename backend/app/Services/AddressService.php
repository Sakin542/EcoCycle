<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A user's saved addresses. Rules:
 *  - The owner is always the authenticated user, never a request field.
 *  - Each user has at most one default address (also enforced by a unique index).
 *    The first address becomes the default automatically.
 *  - An address used by an open collection request cannot be deleted.
 *  - Deleting the default promotes the most recently updated remaining address.
 *  - Deletion is soft, so past requests keep showing where they were collected.
 * Every change locks the user's row, so concurrent requests can't race.
 */
class AddressService
{
    public const MAX_ADDRESSES = 10;

    /** @return Collection<int, Address> default first, then newest */
    public function list(User $user): Collection
    {
        return $user->addresses()->orderByDesc('is_default')->latest()->latest('id')->get();
    }

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data): Address
    {
        return DB::transaction(function () use ($user, $data) {
            $this->lockUser($user);

            $count = $user->addresses()->count();
            if ($count >= self::MAX_ADDRESSES) {
                throw new ApiException('You can save up to '.self::MAX_ADDRESSES.' addresses. Delete one to add another.', 422);
            }

            $makeDefault = $count === 0 || (bool) ($data['is_default'] ?? false);
            if ($makeDefault) {
                $this->clearDefault($user);
            }

            $address = $user->addresses()->make($this->attributes($data));
            $address->forceFill(['is_default' => $makeDefault])->save();

            return $address->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Address $address, array $data): Address
    {
        return DB::transaction(function () use ($address, $data) {
            $this->lockUser($address->user);

            $attributes = $this->attributes($data);

            // A new division/district without an upazila clears the old upazila.
            $moved = (isset($attributes['division']) && $attributes['division'] !== $address->division)
                || (isset($attributes['district']) && $attributes['district'] !== $address->district);
            if ($moved && ! array_key_exists('upazila', $data)) {
                $attributes['upazila'] = null;
            }

            $address->fill($attributes)->save();

            // is_default: true promotes this address; false is ignored for the
            // current default (choose another default instead).
            if (($data['is_default'] ?? false) && ! $address->is_default) {
                $this->clearDefault($address->user);
                $address->forceFill(['is_default' => true])->save();
            }

            return $address->refresh();
        });
    }

    public function setDefault(Address $address): Address
    {
        return DB::transaction(function () use ($address) {
            $this->lockUser($address->user);

            if (! $address->is_default) {
                $this->clearDefault($address->user);
                $address->forceFill(['is_default' => true])->save();
            }

            return $address->refresh();
        });
    }

    /** @return Address|null the address that became the new default, if any */
    public function delete(Address $address): ?Address
    {
        return DB::transaction(function () use ($address) {
            $user = $address->user;
            $this->lockUser($user);

            $active = CollectionRequest::open()->where('address_id', $address->id)->pluck('request_code');
            if ($active->isNotEmpty()) {
                throw new ApiException(
                    'This address is used by an active pickup request ('.$active->implode(', ').'). '
                    .'Complete or cancel the request before deleting the address.',
                    409,
                );
            }

            $wasDefault = $address->is_default;
            $address->forceFill(['is_default' => false])->save();
            $address->delete();

            if (! $wasDefault) {
                return null;
            }

            $next = $user->addresses()->latest('updated_at')->latest('id')->first();
            $next?->forceFill(['is_default' => true])->save();

            return $next;
        });
    }

    /** True if the address is referenced by an open collection request. */
    public function isInUse(Address $address): bool
    {
        return CollectionRequest::open()->where('address_id', $address->id)->exists();
    }

    private function lockUser(User $user): void
    {
        User::whereKey($user->id)->lockForUpdate()->first();
    }

    private function clearDefault(User $user): void
    {
        $user->addresses()->where('is_default', true)->update(['is_default' => false]);
    }

    /**
     * Only address fields: user_id and is_default are never taken from input here.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'address_type', 'label', 'division', 'district', 'upazila', 'area',
            'street_address', 'postal_code', 'latitude', 'longitude',
        ]));
    }
}
