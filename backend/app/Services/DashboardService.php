<?php

namespace App\Services;

use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\WasteCategory;

/**
 * Dashboard figures, computed from live data. Sections for pickups,
 * recycling and rewards are added as those modules are built.
 */
class DashboardService
{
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
                'recyclable' => WasteCategory::active()->where('is_recyclable', true)->count(),
            ],
        ];
    }
}
