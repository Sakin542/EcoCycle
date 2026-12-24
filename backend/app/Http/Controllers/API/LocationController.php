<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\BangladeshGeography;
use App\Services\ReverseGeocoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocationController extends Controller
{
    /** Divisions › districts › upazilas for the address dropdowns. Cacheable by clients. */
    public function bangladesh(BangladeshGeography $geo): JsonResponse
    {
        return ApiResponse::success($geo->tree(), 'Bangladesh locations retrieved')
            ->header('Cache-Control', 'public, max-age=86400');
    }

    /**
     * A map point for a typed address (OpenStreetMap Nominatim, Bangladesh only). Send the
     * parts; the most precise match is tried first, then the area without the house / road.
     */
    public function search(Request $request, ReverseGeocoder $geocoder): JsonResponse
    {
        $v = $request->validate([
            'street_address' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:100'],
            'upazila' => ['nullable', 'string', 'max:100'],
            'district' => ['required', 'string', 'max:60'],
            'division' => ['nullable', 'string', 'max:60'],
        ]);
        $tail = array_filter([$v['upazila'] ?? null, $v['district'], $v['division'] ?? null, 'Bangladesh']);
        $candidates = [
            implode(', ', array_filter([$v['street_address'] ?? null, $v['area'] ?? null, ...$tail])),
            implode(', ', array_filter([$v['area'] ?? null, ...$tail])),
            implode(', ', $tail),
        ];

        return ApiResponse::success($geocoder->search($candidates), 'Map point for this address. Drag the pin to the exact place.');
    }

    /** Suggested address for a map point (OpenStreetMap Nominatim). */
    public function reverse(Request $request, ReverseGeocoder $geocoder): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return ApiResponse::success(
            $geocoder->reverse((float) $data['lat'], (float) $data['lng']),
            'Suggested address. Please check it before saving.',
        );
    }
}
