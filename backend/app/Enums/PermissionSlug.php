<?php

namespace App\Enums;

/**
 * Fine-grained abilities, checked by the `permission` middleware and by
 * policies. Grants per role live in RolePermissionSeeder::GRANTS.
 *
 * Permissions for modules that are not built yet (pickups, recycling, ...)
 * are defined now so the role matrix is complete and routes can be gated.
 */
enum PermissionSlug: string
{
    // Platform (Super Admin)
    case AdminsManage = 'admins.manage';
    case SettingsManage = 'settings.manage';
    case AnalyticsViewPlatform = 'analytics.view-platform';

    // Administration
    case UsersView = 'users.view';
    case UsersManage = 'users.manage';
    case RolesAssign = 'roles.assign';
    case WasteCategoriesManage = 'waste-categories.manage';
    case WasteReportsManage = 'waste-reports.manage';
    case WasteReportsVerify = 'waste-reports.verify';
    case CleanupsManage = 'cleanups.manage';
    case PickupsManage = 'pickups.manage';
    case RecyclingCentersManage = 'recycling-centers.manage';
    case ReportsView = 'reports.view';
    case DashboardViewSystem = 'dashboard.view-system';
    case VehiclesView = 'vehicles.view';
    case VehiclesManage = 'vehicles.manage';
    case VehiclesReports = 'vehicles.reports';
    case RoutesManage = 'routes.manage';
    case SmartBinsManage = 'smart-bins.manage';
    case WasteBankManage = 'waste-bank.manage';
    case MaterialPricesManage = 'material-prices.manage';
    case MarketplaceModerate = 'marketplace.moderate';
    case OrganizationsVerify = 'organizations.verify';

    // Every signed-in role
    case ProfileManage = 'profile.manage';
    case MarketplaceUse = 'marketplace.use';
    case ReuseUse = 'reuse.use';

    // Resident
    case PickupsCreate = 'pickups.create';
    case CollectionsViewOwn = 'collections.view-own';
    case RewardsViewOwn = 'rewards.view-own';
    case ImpactViewOwn = 'impact.view-own';
    case FeedbackCreate = 'feedback.create';
    case WasteReportsCreate = 'waste-reports.create';
    case SmartBinsReport = 'smart-bins.report';
    case RecyclingSubmit = 'recycling.submit';
    case WasteBankViewOwn = 'waste-bank.view-own';
    case WasteBankRedeem = 'waste-bank.redeem';

    // Collection Agent
    case PickupsViewAssigned = 'pickups.view-assigned';
    case CollectionsUpdateStatus = 'collections.update-status';
    case MeasurementsRecord = 'measurements.record';
    case EvidenceUpload = 'evidence.upload';
    case RoutesViewAssigned = 'routes.view-assigned';
    case WasteReportsHandle = 'waste-reports.handle';
    case VehiclesLogUsage = 'vehicles.log-usage';
    case SmartBinsUpdateLevel = 'smart-bins.update-level';

    // Recycling Center Manager
    case RecyclingCenterManageOwn = 'recycling-center.manage-own';
    case IncomingWasteView = 'incoming-waste.view';
    case RecyclingRecord = 'recycling.record';
    case ProcessingUpdateStatus = 'processing.update-status';
    case RecyclingRecordsView = 'recycling-records.view';
    case WasteBankPayCash = 'waste-bank.pay-cash';
    case MaterialPricesSuggest = 'material-prices.suggest';

    public function label(): string
    {
        return match ($this) {
            self::AdminsManage => 'Manage administrators',
            self::SettingsManage => 'Manage platform settings',
            self::AnalyticsViewPlatform => 'View platform-wide analytics',
            self::UsersView => 'View users',
            self::UsersManage => 'Update users and their status',
            self::RolesAssign => 'Assign roles to users',
            self::WasteCategoriesManage => 'Create, update and delete waste categories',
            self::WasteReportsManage => 'Review, prioritise and assign waste reports',
            self::WasteReportsVerify => 'Verify waste reports, review evidence and duplicates',
            self::CleanupsManage => 'Assign cleanups and review completed cleanup work',
            self::PickupsManage => 'Manage all pickup requests',
            self::RecyclingCentersManage => 'Manage recycling centers',
            self::ReportsView => 'View administrative reports',
            self::DashboardViewSystem => 'View system-wide dashboard statistics',
            self::VehiclesView => 'View vehicles, documents, maintenance and logs',
            self::VehiclesManage => 'Register, assign and maintain vehicles',
            self::VehiclesReports => 'View vehicle cost reports',
            self::RoutesManage => 'Plan, assign and follow collection routes',
            self::SmartBinsManage => 'Register and manage smart bins, maintenance and problem reports',
            self::WasteBankManage => 'Manage waste bank accounts, deposits, redemptions and adjustments',
            self::MaterialPricesManage => 'Set and approve material prices',
            self::MarketplaceModerate => 'Moderate the marketplace and reuse board: reports, disputes, word lists',
            self::OrganizationsVerify => 'Check and approve recycler and NGO verifications',
            self::ProfileManage => 'Manage own profile',
            self::MarketplaceUse => 'Sell materials, make offers and chat on the recycling marketplace',
            self::ReuseUse => 'Give and request free items on the reuse board',
            self::PickupsCreate => 'Create pickup requests',
            self::CollectionsViewOwn => 'Track own collections',
            self::RewardsViewOwn => 'View own rewards',
            self::ImpactViewOwn => 'View own environmental impact',
            self::FeedbackCreate => 'Submit feedback',
            self::WasteReportsCreate => 'Submit and track own waste reports',
            self::SmartBinsReport => 'Find public bins and report full or damaged bins',
            self::RecyclingSubmit => 'Submit recyclable waste to a recycling center',
            self::WasteBankViewOwn => 'View own waste bank balance, deposits and statements',
            self::WasteBankRedeem => 'Request a payout from own waste bank balance',
            self::PickupsViewAssigned => 'View assigned pickups',
            self::CollectionsUpdateStatus => 'Update collection status',
            self::MeasurementsRecord => 'Record collected waste measurements',
            self::EvidenceUpload => 'Upload collection evidence',
            self::RoutesViewAssigned => 'View assigned routes',
            self::WasteReportsHandle => 'Be assigned waste reports to inspect or clear',
            self::VehiclesLogUsage => 'Log fuel and trips for own assigned vehicle',
            self::SmartBinsUpdateLevel => 'View bins, record fill levels, mark emptied and report bin problems',
            self::RecyclingCenterManageOwn => 'Manage own recycling center information',
            self::IncomingWasteView => 'View incoming waste',
            self::RecyclingRecord => 'Record recycling activities',
            self::ProcessingUpdateStatus => 'Update processing status',
            self::RecyclingRecordsView => 'View recycling records',
            self::WasteBankPayCash => 'Pay approved cash redemptions at own recycling center',
            self::MaterialPricesSuggest => 'Suggest material prices for own recycling center',
        };
    }

    public function group(): string
    {
        return explode('.', $this->value)[0];
    }
}
