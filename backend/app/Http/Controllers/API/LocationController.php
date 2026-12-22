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
