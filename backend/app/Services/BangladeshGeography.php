<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Bangladesh's divisions › districts › upazilas, from resources/data/bangladesh-locations.json
 * (derived from nuhil/bangladesh-geocode, MIT). One source for the React dropdowns
 * (GET /locations/bangladesh) and for backend validation of addresses.
 */
class BangladeshGeography
{
    private const FILE = 'data/bangladesh-locations.json';

    /** City areas (metropolitan police thanas), listed with the upazilas of their district. */
    private const THANAS = 'data/bangladesh-city-thanas.json';

    /** @var array<string, mixed>|null */
    private ?array $tree = null;

    /** @return array<string, mixed> {source, license, divisions: [...]} */
    public function tree(): array
    {
        return $this->tree ??= Cache::rememberForever('bangladesh-locations.v2', function () {
            $json = file_get_contents(resource_path(self::FILE));
            $data = $json === false ? null : json_decode($json, true);

            if (! is_array($data) || ! isset($data['divisions'])) {
                throw new RuntimeException('Bangladesh location data is missing or invalid: '.self::FILE);
            }

            // City districts also list their thanas (e.g. Dhanmondi, Mirpur), which city
            // addresses use instead of an upazila. Every other district gets an empty list.
            $thanas = json_decode((string) @file_get_contents(resource_path(self::THANAS)), true)['districts'] ?? [];
            foreach ($data['divisions'] as &$division) {
                foreach ($division['districts'] as &$district) {
                    $district['thanas'] = array_map(fn ($name) => ['name' => $name], $thanas[$district['name']] ?? []);
                }
            }
            unset($division, $district);

            return $data;
        });
    }

    /** @return list<string> */
    public function divisionNames(): array
    {
        return array_column($this->tree()['divisions'], 'name');
    }

    /** @return array<string, mixed>|null */
    public function district(string $division, string $district): ?array
    {
        foreach ($this->tree()['divisions'] as $d) {
            if ($d['name'] === $division) {
                foreach ($d['districts'] as $x) {
                    if ($x['name'] === $district) {
                        return $x;
                    }
                }
            }
        }

        return null;
    }

    public function isDivision(string $division): bool
    {
        return in_array($division, $this->divisionNames(), true);
    }

    public function isDistrictOf(string $district, string $division): bool
    {
        return $this->district($division, $district) !== null;
    }

    public function isUpazilaOf(string $upazila, string $district, string $division): bool
    {
        $found = $this->district($division, $district);

        return $found !== null && (in_array($upazila, array_column($found['upazilas'], 'name'), true)
            || in_array($upazila, array_column($found['thanas'] ?? [], 'name'), true));
    }
}
