<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Coordinates → a suggested address, via OpenStreetMap Nominatim, called from
 * the server so the browser needs no key and the usage policy is respected:
 * an identifying User-Agent, at most one request per second for the whole app,
 * and cached answers. Results are suggestions only: the user reviews and edits
 * them, and the address form still validates division/district/upazila.
 * https://operations.osmfoundation.org/policies/nominatim/
 */
class ReverseGeocoder
{
    public function __construct(private readonly BangladeshGeography $geo) {}

    /** @return array<string, mixed> */
    public function reverse(float $latitude, float $longitude): array
    {
        // ~11 m grid: nearby clicks share one cached answer.
        $lat = round($latitude, 4);
        $lng = round($longitude, 4);
        $key = "reverse-geocode:{$lat},{$lng}";

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        if (! RateLimiter::attempt('nominatim-global', 1, fn () => true, 1)) {
            throw new ApiException('The address lookup is busy. Please try again in a moment.', 429);
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('ecocycle.geocoding.user_agent'),
                'Accept-Language' => 'en',
            ])
                ->timeout(6)
                ->get(config('ecocycle.geocoding.reverse_url'), [
                    'format' => 'jsonv2', 'lat' => $lat, 'lon' => $lng, 'zoom' => 18, 'addressdetails' => 1,
                ]);
        } catch (Throwable $e) {
            Log::warning('Reverse geocoding failed', ['exception' => $e::class]);
            throw new ApiException('The address lookup is unavailable right now. You can still type the address.', 503);
        }

        if ($response->status() === 429) {
            throw new ApiException('The address lookup is busy. Please try again in a moment.', 429);
        }

        if ($response->failed() || ! is_array($response->json('address'))) {
            throw new ApiException('No address was found for this location. You can type it instead.', 404);
        }

        $result = $this->toSuggestion($response->json(), $lat, $lng);
        Cache::put($key, $result, now()->addDays(30));

        return $result;
    }

    /**
     * An address typed by the person → a map point (OpenStreetMap Nominatim search, Bangladesh
     * only). The most precise version is tried first, then without the house / road, so a pin
     * still lands in the right area. Same rate limit, User-Agent and cache as reverse().
     *
     * @param  list<string>  $candidates  most precise first
     * @return array<string, mixed>
     */
    public function search(array $candidates): array
    {
        foreach (array_values(array_unique(array_filter(array_map('trim', $candidates)))) as $i => $q) {
            $key = 'geocode-search:'.md5(mb_strtolower($q));
            $hit = Cache::get($key);
            if ($hit === null) {
                if (! RateLimiter::attempt('nominatim-global', 1, fn () => true, 1)) {
                    // One request per second for the whole app: wait once, then give up.
                    usleep(1_050_000);
                    if (! RateLimiter::attempt('nominatim-global', 1, fn () => true, 1)) {
                        throw new ApiException('The address lookup is busy. Please try again in a moment.', 429);
                    }
                }
                try {
                    $response = Http::withHeaders(['User-Agent' => config('ecocycle.geocoding.user_agent'), 'Accept-Language' => 'en'])
                        ->timeout(6)
                        ->get(config('ecocycle.geocoding.search_url'), ['format' => 'jsonv2', 'q' => $q, 'countrycodes' => 'bd', 'limit' => 1, 'addressdetails' => 1]);
                } catch (Throwable $e) {
                    Log::warning('Address search failed', ['exception' => $e::class]);
                    throw new ApiException('The address lookup is unavailable right now. You can still drop the pin on the map.', 503);
                }
                if ($response->status() === 429) {
                    throw new ApiException('The address lookup is busy. Please try again in a moment.', 429);
                }
                $place = $response->successful() ? ($response->json()[0] ?? null) : null;
                $hit = is_array($place) && isset($place['lat'], $place['lon']) ? $place : false;
                Cache::put($key, $hit, now()->addDays(30));
            }
            if ($hit) {
                $lat = round((float) $hit['lat'], 7);
                $lng = round((float) $hit['lon'], 7);

                return (is_array($hit['address'] ?? null) ? $this->toSuggestion($hit, $lat, $lng) : [
                    'display_name' => $hit['display_name'] ?? null, 'latitude' => $lat, 'longitude' => $lng, 'attribution' => 'Data © OpenStreetMap contributors, ODbL',
                ]) + ['precision' => $i === 0 ? 'address' : 'area'];
            }
        }

        throw new ApiException('This address was not found on the map. Drop the pin by hand instead.', 404);
    }

    /** @param array<string, mixed> $place */
    private function toSuggestion(array $place, float $lat, float $lng): array
    {
        $a = $place['address'];
        $division = $this->matchDivision($a['state'] ?? '');
        $district = $division ? $this->matchDistrict($division, [$a['state_district'] ?? '', $a['county'] ?? '', $a['city'] ?? '']) : null;

        return [
            'suggestion' => [
                'division' => $division,
                'district' => $district,
                'upazila' => null, // OSM rarely matches official upazila names; the user picks it.
                'area' => $a['suburb'] ?? $a['neighbourhood'] ?? $a['quarter'] ?? $a['city_district'] ?? null,
                'street_address' => trim(implode(' ', array_filter([$a['house_number'] ?? null, $a['road'] ?? null]))) ?: null,
                'postal_code' => isset($a['postcode']) && preg_match('/^\d{4}$/', $a['postcode']) ? $a['postcode'] : null,
            ],
            'display_name' => $place['display_name'] ?? null,
            'latitude' => $lat,
            'longitude' => $lng,
            'country_code' => $a['country_code'] ?? null,
            'attribution' => 'Data © OpenStreetMap contributors, ODbL',
        ];
    }

    private function matchDivision(string $state): ?string
    {
        $state = strtolower(str_replace([' Division', ' division'], '', $state));
        // OSM uses older spellings for a few divisions.
        $aliases = ['chittagong' => 'chattogram', 'barisal' => 'barishal'];
        $state = $aliases[$state] ?? $state;

        foreach ($this->geo->divisionNames() as $name) {
            if (strtolower($name) === $state) {
                return $name;
            }
        }

        return null;
    }

    /** @param list<string> $candidates */
    private function matchDistrict(string $division, array $candidates): ?string
    {
        $aliases = ['chittagong' => 'chattogram', 'barisal' => 'barishal', 'comilla' => 'cumilla', 'bogra' => 'bogura', 'jessore' => 'jashore'];

        foreach ($candidates as $candidate) {
            $c = strtolower(trim(str_replace(' District', '', $candidate)));
            $c = $aliases[$c] ?? $c;

            foreach ($this->geo->tree()['divisions'] as $d) {
                if ($d['name'] !== $division) {
                    continue;
                }
                foreach ($d['districts'] as $x) {
                    if (strtolower($x['name']) === $c) {
                        return $x['name'];
                    }
                }
            }
        }

        return null;
    }
}
