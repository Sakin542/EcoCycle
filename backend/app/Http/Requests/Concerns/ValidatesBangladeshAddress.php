<?php

namespace App\Http\Requests\Concerns;

use App\Services\BangladeshGeography;
use Illuminate\Validation\Validator;

/**
 * After the basic rules pass, checks that the district belongs to the division
 * and the upazila to the district, using the same data as the React dropdowns.
 * Works for full payloads (store) and partial ones (update, merged with the
 * existing address).
 */
trait ValidatesBangladeshAddress
{
    /** @param array{division?: string, district?: string, upazila?: string|null} $current */
    protected function checkHierarchy(Validator $validator, array $current = []): void
    {
        if ($validator->errors()->hasAny(['division', 'district', 'upazila'])) {
            return;
        }

        $geo = app(BangladeshGeography::class);
        $division = $this->input('division', $current['division'] ?? null);
        $district = $this->input('district', $current['district'] ?? null);
        $upazila = $this->has('upazila') ? $this->input('upazila') : ($current['upazila'] ?? null);

        if (! is_string($division) || ! $geo->isDivision($division)) {
            $validator->errors()->add('division', 'Select a valid division.');

            return;
        }

        if (! is_string($district) || ! $geo->isDistrictOf($district, $division)) {
            $validator->errors()->add('district', "Select a district in {$division} division.");

            return;
        }

        if ($upazila !== null && $upazila !== '' && ! $geo->isUpazilaOf((string) $upazila, $district, $division)) {
            $validator->errors()->add('upazila', "Select an upazila in {$district} district, or leave it empty for a city area.");
        }
    }
}
