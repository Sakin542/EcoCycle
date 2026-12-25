<?php

namespace Database\Seeders;

use App\Enums\PermissionSlug;
use App\Enums\RoleSlug;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates every role and permission from the enums and grants permissions.
 * Safe to re-run: it updates existing rows instead of duplicating them.
 */
class RolePermissionSeeder extends Seeder
{
    /**
     * Permissions per role. Super Admin is not listed: it is granted every
     * permission (and User::hasPermission passes it for any future ones).
     * Only Super Admin holds admins.manage, settings.manage and
     * analytics.view-platform.
     *
     * @var array<string, list<PermissionSlug>>
     */
    private const GRANTS = [
        'admin' => [
            PermissionSlug::UsersView,
            PermissionSlug::UsersManage,
            PermissionSlug::RolesAssign,
            PermissionSlug::WasteCategoriesManage,
            PermissionSlug::WasteReportsManage,
            PermissionSlug::WasteReportsVerify,
            PermissionSlug::CleanupsManage,
            PermissionSlug::PickupsManage,
            PermissionSlug::RecyclingCentersManage,
            PermissionSlug::ReportsView,
            PermissionSlug::DashboardViewSystem,
            PermissionSlug::VehiclesView,
            PermissionSlug::VehiclesManage,
            PermissionSlug::VehiclesReports,
            PermissionSlug::RoutesManage,
            PermissionSlug::SmartBinsManage,
            PermissionSlug::SmartBinsUpdateLevel,
            PermissionSlug::WasteBankManage,
            PermissionSlug::MaterialPricesManage,
            PermissionSlug::MarketplaceModerate,
            PermissionSlug::OrganizationsVerify,
            PermissionSlug::MarketplaceUse,
            PermissionSlug::ReuseUse,
            PermissionSlug::ProfileManage,
        ],
        'recycling_center_manager' => [
            PermissionSlug::ProfileManage,
            PermissionSlug::RecyclingCenterManageOwn,
            PermissionSlug::IncomingWasteView,
            PermissionSlug::RecyclingRecord,
            PermissionSlug::ProcessingUpdateStatus,
            PermissionSlug::RecyclingRecordsView,
            PermissionSlug::WasteBankPayCash,
            PermissionSlug::MaterialPricesSuggest,
            PermissionSlug::MarketplaceUse,
            PermissionSlug::ReuseUse,
        ],
        'collection_agent' => [
            PermissionSlug::ProfileManage,
            PermissionSlug::PickupsViewAssigned,
            PermissionSlug::CollectionsUpdateStatus,
            PermissionSlug::MeasurementsRecord,
            PermissionSlug::EvidenceUpload,
            PermissionSlug::RoutesViewAssigned,
            PermissionSlug::WasteReportsHandle,
            PermissionSlug::VehiclesLogUsage,
            PermissionSlug::SmartBinsUpdateLevel,
            PermissionSlug::MarketplaceUse,
            PermissionSlug::ReuseUse,
        ],
        'resident' => [
            PermissionSlug::ProfileManage,
            PermissionSlug::PickupsCreate,
            PermissionSlug::CollectionsViewOwn,
            PermissionSlug::RewardsViewOwn,
            PermissionSlug::ImpactViewOwn,
            PermissionSlug::FeedbackCreate,
            PermissionSlug::WasteReportsCreate,
            PermissionSlug::SmartBinsReport,
            PermissionSlug::RecyclingSubmit,
            PermissionSlug::WasteBankViewOwn,
            PermissionSlug::WasteBankRedeem,
            PermissionSlug::MarketplaceUse,
            PermissionSlug::ReuseUse,
        ],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $permissions = collect(PermissionSlug::cases())->mapWithKeys(fn (PermissionSlug $p) => [
                $p->value => Permission::updateOrCreate(
                    ['slug' => $p->value],
                    ['name' => $p->label(), 'group' => $p->group()],
                ),
            ]);

            foreach (RoleSlug::cases() as $roleSlug) {
                $role = Role::updateOrCreate(
                    ['slug' => $roleSlug->value],
                    ['name' => $roleSlug->label(), 'level' => $roleSlug->level()],
                );

                $granted = $roleSlug === RoleSlug::SuperAdmin
                    ? $permissions->values()
                    : collect(self::GRANTS[$roleSlug->value])->map(fn (PermissionSlug $p) => $permissions[$p->value]);

                $role->permissions()->sync($granted->pluck('id'));
            }

            // Drop permissions that were removed from the enum.
            Permission::whereNotIn('slug', $permissions->keys())->delete();
        });
    }
}
