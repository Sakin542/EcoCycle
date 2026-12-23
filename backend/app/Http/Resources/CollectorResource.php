<?php

namespace App\Http\Resources;

use App\Models\Collector;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A collector profile (STEP 11). Staff notes and the verifier's name are staff-only;
 * forSelf() is the collector's own view.
 *
 * @mixin Collector
 */
class CollectorResource extends JsonResource
{
    private bool $self = false;

    public function forSelf(): static
    {
        $this->self = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $vehicle = $this->relationLoaded('vehicles') ? $this->vehicles->first() : null;

        return [
            'id' => $this->id,
            'employee_code' => $this->employee_code,
            'availability_status' => $this->availability_status?->value,
            'verification_status' => $this->verification_status?->value,
            'verification_note' => $this->verification_note,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'joining_date' => $this->joining_date?->toDateString(),
            'service_area' => $this->service_area,
            'emergency_contact_name' => $this->emergency_contact_name,
            'emergency_contact_phone' => $this->emergency_contact_phone,
            'open_pickups' => $this->open_collections_count ?? null,
            'current_vehicle' => $vehicle ? ['id' => $vehicle->id, 'vehicle_code' => $vehicle->vehicle_code, 'vehicle_type' => $vehicle->vehicle_type?->value] : null,
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
                'phone' => $this->user->phone,
                'status' => $this->user->status?->value,
                'roles' => $this->user->relationLoaded('roles') ? $this->user->roles->pluck('slug')->values() : null,
            ] : null),
            'can_take_pickups' => $this->relationLoaded('user') ? (bool) $this->isEligible() : null,
            'created_at' => $this->created_at?->toIso8601String(),
            $this->mergeWhen(! $this->self, fn () => [
                'staff_notes' => $this->staff_notes,
                'verified_by' => $this->whenLoaded('verifier', fn () => $this->verifier ? ['id' => $this->verifier->id, 'name' => $this->verifier->name] : null),
            ]),
        ];
    }
}
