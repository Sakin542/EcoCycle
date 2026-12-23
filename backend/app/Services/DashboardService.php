<?php

namespace App\Services;

use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\WasteCategory;

/**
 * Dashboard figures, computed from live data: the user's month (waste, recycling,
 * CO2, points), their points and level, their next pickups, and system totals for staff.
 */
class DashboardService
{
    public function __construct(private readonly UserImpactService $impact) {}

    /** @return array<string, mixed> */
    public function summary(User $user): array
    {
        $summary = [
            'user' => [
                'role' => $user->primaryRole()?->slug,
                'member_since' => $user->created_at?->toIso8601String(),
                'email_verified' => $user->hasVerifiedEmail(),
            ],
            'waste_categories' => [
                'active' => WasteCategory::active()->count(),
            ],
        ];

        // The user's own month, points and next pickups (STEP: dashboard pages).
        $rewards = $this->impact->rewards($user);
        $summary['impact'] = $this->impact->monthImpact($user);
        $summary['rewards'] = ['balance' => $rewards['balance'], 'level' => $rewards['level']];
        $summary['upcoming_pickups'] = $this->impact->upcomingPickups($user)->map(fn ($r) => [
            'id' => $r->id,
            'request_code' => $r->request_code,
            'status' => $r->status?->value,
            'status_label' => $r->status?->label(),
            'date' => $r->requested_date?->toDateString(),
            'window' => $r->timeSlot?->window(),
            'slot' => $r->timeSlot?->name,
            'category' => $r->category?->name,
            'estimated_quantity' => $r->estimated_quantity === null ? null : (float) $r->estimated_quantity,
            'quantity_unit' => $r->quantity_unit?->value ?? $r->quantity_unit,
            'place' => $r->address?->label ?: $r->address?->area,
        ])->values();

        if ($user->hasPermission(PermissionSlug::DashboardViewSystem)) {
            $summary['system'] = $this->systemStats();
        }

        return $summary;
    }

    /** @return array<string, mixed> */
    private function systemStats(): array
    {
        $byStatus = User::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'users' => [
                'total' => (int) $byStatus->sum(),
                'active' => (int) ($byStatus[UserStatus::Active->value] ?? 0),
                'suspended' => (int) ($byStatus[UserStatus::Suspended->value] ?? 0),
                'by_role' => Role::query()->withCount('users')->orderByDesc('level')->pluck('users_count', 'slug'),
            ],
            'waste_categories' => [
                'total' => WasteCategory::count(),
                'active' => WasteCategory::active()->count(),
                'recyclable' => WasteCategory::active()->recyclable()->count(),
            ],
        ];
    }
}
