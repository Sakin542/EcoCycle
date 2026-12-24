<?php

namespace App\Http\Controllers\API;

use App\Enums\SmartBinStatus;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\RecyclingCenter;
use App\Models\SmartBin;
use App\Services\DuplicateDetectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The places on the dashboard's recycling map: active recycling centres and the smart bins
 * that serve as collection points. Read-only and for any signed-in user. With the user's
 * position (`lat`, `lng`) each place gets `distance_km` and the list is sorted nearest first.
 * Bin fill levels change live over the WebSocket (`recycling-map` channel, `bin.updated`).
 */
class RecyclingMapController extends Controller
{
    public function __construct(private readonly DuplicateDetectionService $geo) {}

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);

        // STEP 17: verified, active centers only, with their own location (never the manager's address).
        $centers = RecyclingCenter::query()->publicVisible()
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->get()
            ->map(fn (RecyclingCenter $c) => [
                'id' => 'center-'.$c->id,
                'type' => 'center',
                'name' => $c->name,
                'address' => $c->locationText() ?: null,
                'phone' => $c->phone,
                'operating_status' => $c->operating_status?->value,
                'latitude' => (float) $c->latitude,
                'longitude' => (float) $c->longitude,
            ]);

        $bins = SmartBin::query()->with('category')
            ->whereIn('status', [SmartBinStatus::Active->value, SmartBinStatus::Full->value])
            ->get()
            ->map(fn (SmartBin $b) => [
                'id' => 'bin-'.$b->id,
                'type' => 'bin',
                'name' => $b->name ?: trim(($b->category?->name ?? 'Mixed').' bin '.$b->bin_code),
                // The bin's own location (STEP 14); never an address that belongs to a person.
                'address' => $b->locationText() ?: null,
                'category' => $b->category?->name,
                'fill_percentage' => $b->last_reading_at ? $b->current_fill_percentage : null,
                'status' => $b->status?->value,
                'updated_at' => $b->last_reading_at?->toIso8601String(),
                'latitude' => (float) $b->latitude,
                'longitude' => (float) $b->longitude,
            ]);

        $points = $centers->concat($bins);
        if (isset($v['lat'])) {
            $points = $points->map(fn ($p) => $p + [
                'distance_km' => round($this->geo->distanceMeters((float) $v['lat'], (float) $v['lng'], $p['latitude'], $p['longitude']) / 1000, 1),
            ])->sortBy('distance_km');
        }

        return ApiResponse::success($points->values(), 'Map points retrieved successfully');
    }
}
