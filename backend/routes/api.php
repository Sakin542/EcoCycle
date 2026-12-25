<?php

use App\Http\Controllers\API\ActivityController;
use App\Http\Controllers\API\AddressController;
use App\Http\Controllers\API\Admin\BinAlertController;
use App\Http\Controllers\API\Admin\BinMonitoringController;
use App\Http\Controllers\API\Admin\BinTaskController;
use App\Http\Controllers\API\Admin\CleanupAssignmentController as AdminCleanupAssignmentController;
use App\Http\Controllers\API\Admin\CleanupCompletionController;
use App\Http\Controllers\API\Admin\CollectionAssignmentController;
use App\Http\Controllers\API\Admin\CollectionRouteController;
use App\Http\Controllers\API\Admin\CollectionSchedulingController;
use App\Http\Controllers\API\Admin\CollectorController;
use App\Http\Controllers\API\Admin\MaterialPriceController as AdminMaterialPriceController;
use App\Http\Controllers\API\Admin\MissedPickupManagementController;
use App\Http\Controllers\API\Admin\ModerationController as AdminModerationController;
use App\Http\Controllers\API\Admin\OrganizationVerificationController as AdminVerificationController;
use App\Http\Controllers\API\Admin\PickupTimeSlotController as AdminPickupTimeSlotController;
use App\Http\Controllers\API\Admin\RecyclingCenterController as AdminRecyclingCenterController;
use App\Http\Controllers\API\Admin\RecyclingController as AdminRecyclingController;
use App\Http\Controllers\API\Admin\RouteTemplateController;
use App\Http\Controllers\API\Admin\SmartBinController;
use App\Http\Controllers\API\Admin\SmartBinRecordsController;
use App\Http\Controllers\API\Admin\VehicleController;
use App\Http\Controllers\API\Admin\VehicleCostReportController;
use App\Http\Controllers\API\Admin\VehicleRecordsController;
use App\Http\Controllers\API\Admin\WasteBankController as AdminWasteBankController;
use App\Http\Controllers\API\Admin\WasteBankRedemptionController as AdminRedemptionController;
use App\Http\Controllers\API\Admin\WasteCategoryManagementController;
use App\Http\Controllers\API\Admin\WasteItemManagementController;
use App\Http\Controllers\API\Admin\WasteReportDuplicateController;
use App\Http\Controllers\API\Admin\WasteReportManagementController;
use App\Http\Controllers\API\Admin\WasteReportVerificationController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\CenterPriceSuggestionController;
use App\Http\Controllers\API\CenterRedemptionController;
use App\Http\Controllers\API\CenterReviewController;
use App\Http\Controllers\API\CenterSubmissionController;
use App\Http\Controllers\API\CleanupAssignmentController;
use App\Http\Controllers\API\CleanupEvidenceController;
use App\Http\Controllers\API\CollectionHistoryController;
use App\Http\Controllers\API\CollectionRequestController;
use App\Http\Controllers\API\CollectionTrackingController;
use App\Http\Controllers\API\CollectorBinTaskController;
use App\Http\Controllers\API\CollectorBinWorkController;
use App\Http\Controllers\API\CollectorCollectionController;
use App\Http\Controllers\API\CollectorProfileController;
use App\Http\Controllers\API\CollectorRouteController;
use App\Http\Controllers\API\CollectorSmartBinController;
use App\Http\Controllers\API\CollectorVehicleController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\EmailVerificationController;
use App\Http\Controllers\API\FeedbackController;
use App\Http\Controllers\API\HealthController;
use App\Http\Controllers\API\ImpactController;
use App\Http\Controllers\API\LocationController;
use App\Http\Controllers\API\ManagerRecyclingCenterController;
use App\Http\Controllers\API\MarketplaceController;
use App\Http\Controllers\API\MaterialPriceController;
use App\Http\Controllers\API\MissedPickupController;
use App\Http\Controllers\API\MyWasteController;
use App\Http\Controllers\API\NotificationController;
use App\Http\Controllers\API\OrganizationVerificationController;
use App\Http\Controllers\API\PasswordController;
use App\Http\Controllers\API\PickupRequestController;
use App\Http\Controllers\API\PickupTimeSlotController;
use App\Http\Controllers\API\ProfileController;
use App\Http\Controllers\API\RecurringPickupController;
use App\Http\Controllers\API\RecyclingCenterController;
use App\Http\Controllers\API\RecyclingMapController;
use App\Http\Controllers\API\RecyclingRecordController;
use App\Http\Controllers\API\RecyclingSubmissionController;
use App\Http\Controllers\API\ResidentBinController;
use App\Http\Controllers\API\RewardController;
use App\Http\Controllers\API\RoleController;
use App\Http\Controllers\API\TokenController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\WasteBankController;
use App\Http\Controllers\API\WasteBankRedemptionController;
use App\Http\Controllers\API\WasteBankStatementController;
use App\Http\Controllers\API\WasteCategoryController;
use App\Http\Controllers\API\WasteItemController;
use App\Http\Controllers\API\WasteReportController;
use Illuminate\Support\Facades\Route;

/*
| EcoCycle REST API, version 1. Base URL: {APP_URL}/api/v1
|
| Middleware used below:
|   throttle:*     rate limits (see AppServiceProvider)
|   auth:sanctum   requires "Authorization: Bearer <token>"
|   active         rejects suspended accounts
|   verified       requires a verified email address
|   permission:a|b needs permission a OR b (commas mean AND); Super Admin passes
| Policies (app/Policies) add per-record rules such as the role hierarchy.
*/

Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {

    Route::get('/health', [HealthController::class, 'index'])->name('health');

    // Public reference data for address forms (divisions › districts › upazilas).
    Route::get('/locations/bangladesh', [LocationController::class, 'bangladesh'])->name('locations.bangladesh');

    // Public waste catalogue (STEP 07): active categories by slug, and their active items.
    Route::get('/waste-categories', [WasteCategoryController::class, 'index'])->name('waste-categories.index');
    Route::get('/waste-categories/{slug}', [WasteCategoryController::class, 'show'])->name('waste-categories.show');
    Route::get('/waste-categories/{slug}/items', [WasteCategoryController::class, 'items'])->name('waste-categories.items');
    Route::get('/waste-items', [WasteItemController::class, 'index'])->name('waste-items.index');
    Route::get('/waste-items/{id}', [WasteItemController::class, 'show'])->whereNumber('id')->name('waste-items.show');

    // --- Authentication (public) -------------------------------------------
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('/register', [AuthController::class, 'register'])->name('register');
            Route::post('/login', [AuthController::class, 'login'])->name('login');
        });

        Route::middleware('throttle:password-reset')->group(function () {
            Route::post('/forgot-password', [PasswordController::class, 'forgot'])->name('password.forgot');
            Route::post('/reset-password', [PasswordController::class, 'reset'])->name('password.reset');
        });

        // Opened from the verification email; the signature proves who it is for.
        Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->whereNumber('id')
            ->middleware(['signed:relative', 'throttle:verification'])
            ->name('verification.verify');

        // --- Signed in (email verification not required) -------------------
        Route::middleware('auth:sanctum')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

            Route::middleware('active')->group(function () {
                Route::get('/user', [AuthController::class, 'user'])->name('user');
                Route::post('/refresh', [AuthController::class, 'refresh'])->name('refresh');
                Route::post('/logout-all', [AuthController::class, 'logoutEverywhere'])->name('logout-all');
                Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
                Route::delete('/tokens/{token}', [TokenController::class, 'destroy'])->whereNumber('token')->name('tokens.destroy');
                Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])
                    ->middleware('throttle:verification')
                    ->name('verification.send');
            });
        });
    });

    // --- Signed in, active: available before email verification -----------
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        // Own profile (STEP 06). Image uploads: POST with _method=PUT (multipart).
        Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('/profile', [ProfileController::class, 'update'])->middleware('permission:profile.manage')->name('profile.update');
        Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:auth')->name('profile.password');

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        // Live recycling map: centres and smart bins, nearest first when lat/lng are given.
        Route::get('/map/points', [RecyclingMapController::class, 'index'])->name('map.points');
        // In-app notifications (STEP 08).
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
        Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id')->name('notifications.read');
    });

    // --- Signed in, active and email verified -------------------------------
    Route::middleware(['auth:sanctum', 'active', 'verified'])->group(function () {

        // Own points, waste and activity (dashboard pages). Read-only, own data only.
        Route::get('/rewards', [RewardController::class, 'index'])
            ->middleware('permission:rewards.view-own|reports.view')->name('rewards.index');
        Route::get('/my-waste', [MyWasteController::class, 'index'])->name('my-waste.index');
        Route::get('/activity', [ActivityController::class, 'index'])->name('activity.index');
        Route::get('/impact', [ImpactController::class, 'index'])
            ->middleware('permission:impact.view-own|reports.view')->name('impact.index');

        // Own addresses (STEP 06); AddressPolicy enforces ownership.
        Route::apiResource('addresses', AddressController::class);
        Route::patch('/addresses/{address}/default', [AddressController::class, 'setDefault'])->name('addresses.default');
        Route::get('/geocode/reverse', [LocationController::class, 'reverse'])->middleware('throttle:geocode')->name('geocode.reverse');
        Route::get('/geocode/search', [LocationController::class, 'search'])->middleware('throttle:geocode')->name('geocode.search');

        // Administration: Admin, Super Admin
        Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles.assign')->name('roles.index');
        Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view')->name('users.index');
        Route::get('/users/{user}', [UserController::class, 'show'])->middleware('permission:users.view')->name('users.show');
        Route::patch('/users/{user}', [UserController::class, 'update'])->middleware('permission:users.manage')->name('users.update');
        Route::put('/users/{user}/roles', [UserController::class, 'assignRoles'])->middleware('permission:roles.assign')->name('users.roles');

        // Own waste reports (STEP 08). WasteReportPolicy limits each report to its reporter.
        // Creating and uploading photos: multipart/form-data, rate limited.
        Route::middleware('permission:waste-reports.create')->group(function () {
            Route::get('/waste-reports', [WasteReportController::class, 'index'])->name('waste-reports.index');
            Route::get('/waste-reports/summary', [WasteReportController::class, 'summary'])->name('waste-reports.summary');
            Route::post('/waste-reports', [WasteReportController::class, 'store'])->middleware('throttle:waste-reports')->name('waste-reports.store');
            Route::get('/waste-reports/{waste_report}', [WasteReportController::class, 'show'])->whereNumber('waste_report')->name('waste-reports.show');
            Route::put('/waste-reports/{waste_report}', [WasteReportController::class, 'update'])->whereNumber('waste_report')->name('waste-reports.update');
            Route::delete('/waste-reports/{waste_report}', [WasteReportController::class, 'destroy'])->whereNumber('waste_report')->name('waste-reports.destroy');
            Route::post('/waste-reports/{waste_report}/images', [WasteReportController::class, 'storeImages'])
                ->whereNumber('waste_report')->middleware('throttle:waste-reports')->name('waste-reports.images.store');
            Route::delete('/waste-reports/{waste_report}/images/{image}', [WasteReportController::class, 'destroyImage'])
                ->whereNumber(['waste_report', 'image'])->name('waste-reports.images.destroy');
            // STEP 09: answer a request for more evidence (multipart: information, images[]).
            Route::post('/waste-reports/{waste_report}/additional-evidence', [WasteReportController::class, 'additionalEvidence'])
                ->whereNumber('waste_report')->middleware('throttle:waste-reports')->name('waste-reports.additional-evidence');
        });

        // Report verification (STEP 09): Admin, Super Admin. Decisions are recorded in
        // waste_report_verification_histories; staff can't verify their own reports.
        Route::prefix('admin')->name('admin.')->middleware('permission:waste-reports.verify')->group(function () {
            Route::get('/waste-reports/pending', [WasteReportVerificationController::class, 'index'])->name('waste-reports.pending');
            Route::get('/waste-reports/verification-stats', [WasteReportVerificationController::class, 'stats'])->name('waste-reports.verification-stats');
            Route::get('/waste-reports/{waste_report}/verification', [WasteReportVerificationController::class, 'show'])->whereNumber('waste_report')->name('waste-reports.verification');
            Route::patch('/waste-reports/{waste_report}/start-review', [WasteReportVerificationController::class, 'startReview'])->whereNumber('waste_report')->name('waste-reports.start-review');
            Route::patch('/waste-reports/{waste_report}/approve', [WasteReportVerificationController::class, 'approve'])->whereNumber('waste_report')->name('waste-reports.approve');
            Route::patch('/waste-reports/{waste_report}/reject', [WasteReportVerificationController::class, 'reject'])->whereNumber('waste_report')->name('waste-reports.reject');
            Route::patch('/waste-reports/{waste_report}/request-evidence', [WasteReportVerificationController::class, 'requestEvidence'])->whereNumber('waste_report')->name('waste-reports.request-evidence');
            Route::patch('/waste-reports/{waste_report}/evidence-review', [WasteReportVerificationController::class, 'reviewEvidence'])->whereNumber('waste_report')->name('waste-reports.evidence-review');

            // Duplicate detection: suggestions only; a person confirms.
            Route::get('/waste-reports/{waste_report}/duplicates', [WasteReportDuplicateController::class, 'index'])->whereNumber('waste_report')->name('waste-reports.duplicates');
            Route::post('/waste-reports/{waste_report}/detect-duplicates', [WasteReportDuplicateController::class, 'detect'])->whereNumber('waste_report')->name('waste-reports.detect-duplicates');
            Route::get('/waste-report-duplicates/{id}', [WasteReportDuplicateController::class, 'show'])->whereNumber('id')->name('waste-report-duplicates.show');
            Route::patch('/waste-report-duplicates/{id}/review', [WasteReportDuplicateController::class, 'review'])->whereNumber('id')->name('waste-report-duplicates.review');
        });

        // Cleanup assignment and completion review (STEP 09): Admin, Super Admin.
        Route::prefix('admin')->name('admin.')->middleware('permission:cleanups.manage')->group(function () {
            Route::get('/cleanup-assignments', [AdminCleanupAssignmentController::class, 'index'])->name('cleanup-assignments.index');
            Route::get('/cleanup-assignments/options', [AdminCleanupAssignmentController::class, 'options'])->name('cleanup-assignments.options');
            Route::post('/cleanup-assignments', [AdminCleanupAssignmentController::class, 'store'])->name('cleanup-assignments.store');
            Route::get('/cleanup-assignments/{cleanup_assignment}', [AdminCleanupAssignmentController::class, 'show'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.show');
            Route::patch('/cleanup-assignments/{cleanup_assignment}/assign', [AdminCleanupAssignmentController::class, 'assign'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.assign');
            Route::patch('/cleanup-assignments/{cleanup_assignment}/review-completion', [CleanupCompletionController::class, 'review'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.review-completion');
        });

        // Cleanup work (STEP 09): the assigned collector and staff. CleanupAssignmentPolicy
        // limits each job to its current collector (others get 404) and to cleanups.manage.
        Route::middleware('permission:waste-reports.handle|cleanups.manage')->group(function () {
            Route::get('/cleanup-assignments', [CleanupAssignmentController::class, 'index'])->name('cleanup-assignments.index');
            Route::get('/cleanup-assignments/{cleanup_assignment}', [CleanupAssignmentController::class, 'show'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.show');
            Route::patch('/cleanup-assignments/{cleanup_assignment}/status', [CleanupAssignmentController::class, 'status'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.status');
            Route::post('/cleanup-assignments/{cleanup_assignment}/submit-completion', [CleanupAssignmentController::class, 'submitCompletion'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.submit-completion');

            // Before/after photos (multipart: image_type, images[], description, latitude, longitude, captured_at).
            Route::get('/cleanup-assignments/{cleanup_assignment}/evidence', [CleanupEvidenceController::class, 'index'])->whereNumber('cleanup_assignment')->name('cleanup-assignments.evidence.index');
            Route::post('/cleanup-assignments/{cleanup_assignment}/evidence', [CleanupEvidenceController::class, 'store'])
                ->whereNumber('cleanup_assignment')->middleware('throttle:cleanup-evidence')->name('cleanup-assignments.evidence.store');
            Route::delete('/cleanup-assignments/{cleanup_assignment}/evidence/{evidenceId}', [CleanupEvidenceController::class, 'destroy'])
                ->whereNumber(['cleanup_assignment', 'evidenceId'])->name('cleanup-assignments.evidence.destroy');
        });

        // Waste report review (STEP 08): Admin, Super Admin.
        Route::prefix('admin')->name('admin.')->middleware('permission:waste-reports.manage')->group(function () {
            Route::get('/waste-reports', [WasteReportManagementController::class, 'index'])->name('waste-reports.index');
            Route::get('/waste-reports/summary', [WasteReportManagementController::class, 'summary'])->name('waste-reports.summary');
            Route::get('/waste-reports/assignees', [WasteReportManagementController::class, 'assignees'])->name('waste-reports.assignees');
            Route::get('/waste-reports/{waste_report}', [WasteReportManagementController::class, 'show'])->whereNumber('waste_report')->name('waste-reports.show');
            Route::patch('/waste-reports/{waste_report}/status', [WasteReportManagementController::class, 'status'])->whereNumber('waste_report')->name('waste-reports.status');
            Route::patch('/waste-reports/{waste_report}/priority', [WasteReportManagementController::class, 'priority'])->whereNumber('waste_report')->name('waste-reports.priority');
            Route::post('/waste-reports/{waste_report}/assign', [WasteReportManagementController::class, 'assign'])->whereNumber('waste_report')->name('waste-reports.assign');
            Route::post('/waste-reports/{waste_report}/notes', [WasteReportManagementController::class, 'note'])->whereNumber('waste_report')->name('waste-reports.notes');
            // Correct the AI's category for the report's photos (feeds vision:export-training-data).
            Route::patch('/waste-reports/{waste_report}/ai-correction', [WasteReportManagementController::class, 'aiCorrection'])->whereNumber('waste_report')->name('waste-reports.ai-correction');
        });

        // Waste catalogue management (STEP 07). "Delete" archives; nothing is hard deleted.
        // Image uploads: POST with _method=PUT (multipart).
        Route::prefix('admin')->name('admin.')->middleware('permission:waste-categories.manage')->group(function () {
            Route::get('/waste-categories', [WasteCategoryManagementController::class, 'index'])->name('waste-categories.index');
            Route::post('/waste-categories', [WasteCategoryManagementController::class, 'store'])->name('waste-categories.store');
            Route::get('/waste-categories/{waste_category}', [WasteCategoryManagementController::class, 'show'])
                ->whereNumber('waste_category')->withTrashed()->name('waste-categories.show');
            Route::put('/waste-categories/{waste_category}', [WasteCategoryManagementController::class, 'update'])
                ->whereNumber('waste_category')->name('waste-categories.update');
            Route::patch('/waste-categories/{waste_category}/status', [WasteCategoryManagementController::class, 'status'])
                ->whereNumber('waste_category')->name('waste-categories.status');
            Route::delete('/waste-categories/{waste_category}', [WasteCategoryManagementController::class, 'destroy'])
                ->whereNumber('waste_category')->name('waste-categories.destroy');
            Route::patch('/waste-categories/{waste_category}/restore', [WasteCategoryManagementController::class, 'restore'])
                ->whereNumber('waste_category')->withTrashed()->name('waste-categories.restore');

            Route::get('/waste-items', [WasteItemManagementController::class, 'index'])->name('waste-items.index');
            Route::post('/waste-items', [WasteItemManagementController::class, 'store'])->name('waste-items.store');
            Route::put('/waste-items/{waste_item}', [WasteItemManagementController::class, 'update'])->whereNumber('waste_item')->name('waste-items.update');
            Route::patch('/waste-items/{waste_item}/status', [WasteItemManagementController::class, 'status'])->whereNumber('waste_item')->name('waste-items.status');
            Route::delete('/waste-items/{waste_item}', [WasteItemManagementController::class, 'destroy'])->whereNumber('waste_item')->name('waste-items.destroy');
            Route::patch('/waste-items/{waste_item}/restore', [WasteItemManagementController::class, 'restore'])
                ->whereNumber('waste_item')->withTrashed()->name('waste-items.restore');
        });

        // --- Waste collection (STEP 10) -----------------------------------------
        // Time slots and their availability: anyone signed in (the booking checks again).
        Route::get('/pickup-time-slots', [PickupTimeSlotController::class, 'index'])->name('pickup-time-slots.index');
        Route::get('/pickup-time-slots/availability', [PickupTimeSlotController::class, 'availability'])->name('pickup-time-slots.availability');

        // Residents: own pickups, recurring schedules and missed pickup reports. Policies answer 404 for others'.
        Route::middleware('permission:pickups.create')->group(function () {
            Route::get('/collection-requests', [CollectionRequestController::class, 'index'])->name('collection-requests.index');
            Route::post('/collection-requests', [CollectionRequestController::class, 'store'])->middleware('throttle:collection-requests')->name('collection-requests.store');
            Route::get('/collection-requests/{collection_request}', [CollectionRequestController::class, 'show'])->whereNumber('collection_request')->name('collection-requests.show');
            Route::put('/collection-requests/{collection_request}', [CollectionRequestController::class, 'update'])->whereNumber('collection_request')->name('collection-requests.update');
            Route::delete('/collection-requests/{collection_request}', [CollectionRequestController::class, 'destroy'])->whereNumber('collection_request')->name('collection-requests.destroy');

            Route::get('/recurring-pickups', [RecurringPickupController::class, 'index'])->name('recurring-pickups.index');
            Route::post('/recurring-pickups', [RecurringPickupController::class, 'store'])->middleware('throttle:collection-requests')->name('recurring-pickups.store');
            Route::get('/recurring-pickups/{recurring_pickup}', [RecurringPickupController::class, 'show'])->whereNumber('recurring_pickup')->name('recurring-pickups.show');
            Route::put('/recurring-pickups/{recurring_pickup}', [RecurringPickupController::class, 'update'])->whereNumber('recurring_pickup')->name('recurring-pickups.update');
            Route::patch('/recurring-pickups/{recurring_pickup}/pause', [RecurringPickupController::class, 'pause'])->whereNumber('recurring_pickup')->name('recurring-pickups.pause');
            Route::patch('/recurring-pickups/{recurring_pickup}/resume', [RecurringPickupController::class, 'resume'])->whereNumber('recurring_pickup')->name('recurring-pickups.resume');
            Route::delete('/recurring-pickups/{recurring_pickup}', [RecurringPickupController::class, 'destroy'])->whereNumber('recurring_pickup')->name('recurring-pickups.destroy');

            Route::get('/missed-pickups', [MissedPickupController::class, 'index'])->name('missed-pickups.index');
            Route::get('/missed-pickups/eligible', [MissedPickupController::class, 'eligible'])->name('missed-pickups.eligible');
            Route::post('/missed-pickups', [MissedPickupController::class, 'store'])->middleware('throttle:collection-requests')->name('missed-pickups.store');
            Route::get('/missed-pickups/{missed_pickup}', [MissedPickupController::class, 'show'])->whereNumber('missed_pickup')->name('missed-pickups.show');
        });
        Route::middleware('permission:collections.view-own')->group(function () {
            Route::get('/collection-history', [CollectionHistoryController::class, 'index'])->name('collection-history.index');
            Route::get('/collections/{collection_request}', [CollectionHistoryController::class, 'show'])->whereNumber('collection_request')->name('collections.show');
        });

        // Collectors: own pickups and progress. CollectionPolicy limits each run to its collector.
        Route::prefix('collector')->name('collector.')->middleware('permission:pickups.view-assigned')->group(function () {
            Route::get('/collections', [CollectorCollectionController::class, 'index'])->name('collections.index');
            Route::get('/collections/{collection}', [CollectorCollectionController::class, 'show'])->whereNumber('collection')->name('collections.show');
            Route::patch('/collections/{collection}/status', [CollectorCollectionController::class, 'status'])->whereNumber('collection')->name('collections.status');
            // STEP 11: collect with weight + proof photo (multipart), own profile and daily numbers.
            Route::post('/collections/{collection}/complete', [CollectorCollectionController::class, 'complete'])
                ->whereNumber('collection')->middleware('throttle:collection-requests')->name('collections.complete');
            Route::get('/profile', [CollectorProfileController::class, 'show'])->name('profile.show');
            Route::put('/profile', [CollectorProfileController::class, 'update'])->name('profile.update');
            Route::get('/stats', [CollectorProfileController::class, 'stats'])->name('stats');
        });

        // Staff scheduling, assignment, time slots, missed pickups and history: Admin, Super Admin.
        // In /admin/collections/{id}, {id} is the collection request.
        Route::prefix('admin')->name('admin.')->middleware('permission:pickups.manage')->group(function () {
            Route::get('/collection-requests', [CollectionSchedulingController::class, 'index'])->name('collection-requests.index');
            Route::get('/collection-scheduling/stats', [CollectionSchedulingController::class, 'stats'])->name('collection-scheduling.stats');
            Route::get('/collection-scheduling/calendar', [CollectionSchedulingController::class, 'calendar'])->name('collection-scheduling.calendar');
            Route::get('/collection-scheduling/options', [CollectionAssignmentController::class, 'options'])->name('collection-scheduling.options');
            Route::get('/collection-requests/{collection_request}', [CollectionSchedulingController::class, 'show'])->whereNumber('collection_request')->name('collection-requests.show');
            Route::patch('/collection-requests/{collection_request}/approve', [CollectionSchedulingController::class, 'approve'])->whereNumber('collection_request')->name('collection-requests.approve');
            Route::patch('/collection-requests/{collection_request}/reject', [CollectionSchedulingController::class, 'reject'])->whereNumber('collection_request')->name('collection-requests.reject');
            Route::patch('/collections/{collection_request}/schedule', [CollectionSchedulingController::class, 'schedule'])->whereNumber('collection_request')->name('collections.schedule');
            Route::patch('/collections/{collection_request}/assign', [CollectionAssignmentController::class, 'assign'])->whereNumber('collection_request')->name('collections.assign');
            Route::patch('/collections/{collection_request}/reschedule', [CollectionSchedulingController::class, 'reschedule'])->whereNumber('collection_request')->name('collections.reschedule');
            Route::patch('/collections/{collection_request}/status', [CollectionSchedulingController::class, 'status'])->whereNumber('collection_request')->name('collections.status');
            Route::get('/collection-history', [CollectionHistoryController::class, 'adminIndex'])->name('collection-history.index');
            // STEP 11: proof check of a collected pickup ({id} = the collection request).
            Route::patch('/collections/{collection_request}/verify-proof', [CollectionAssignmentController::class, 'verifyProof'])->whereNumber('collection_request')->name('collections.verify-proof');

            // STEP 11: collector registration, profiles, verification and daily statistics.
            Route::get('/collectors', [CollectorController::class, 'index'])->name('collectors.index');
            Route::get('/collectors/candidates', [CollectorController::class, 'candidates'])->name('collectors.candidates');
            Route::get('/collectors/stats', [CollectorController::class, 'stats'])->name('collectors.stats');
            Route::post('/collectors', [CollectorController::class, 'store'])->name('collectors.store');
            Route::get('/collectors/{collector}', [CollectorController::class, 'show'])->whereNumber('collector')->name('collectors.show');
            Route::put('/collectors/{collector}', [CollectorController::class, 'update'])->whereNumber('collector')->name('collectors.update');
            Route::patch('/collectors/{collector}/verification', [CollectorController::class, 'verification'])->whereNumber('collector')->name('collectors.verification');

            Route::get('/pickup-time-slots', [AdminPickupTimeSlotController::class, 'index'])->name('pickup-time-slots.index');
            Route::post('/pickup-time-slots', [AdminPickupTimeSlotController::class, 'store'])->name('pickup-time-slots.store');
            Route::put('/pickup-time-slots/{pickup_time_slot}', [AdminPickupTimeSlotController::class, 'update'])->whereNumber('pickup_time_slot')->name('pickup-time-slots.update');

            Route::get('/missed-pickups', [MissedPickupManagementController::class, 'index'])->name('missed-pickups.index');
            Route::patch('/missed-pickups/{missed_pickup}/review', [MissedPickupManagementController::class, 'review'])->whereNumber('missed_pickup')->name('missed-pickups.review');
            Route::patch('/missed-pickups/{missed_pickup}/resolve', [MissedPickupManagementController::class, 'resolve'])->whereNumber('missed_pickup')->name('missed-pickups.resolve');
        });

        // --- Vehicles (STEP 12) -------------------------------------------------
        // Fixed paths (summary, cost-report, collector-options) come before /{vehicle}.
        Route::prefix('admin/vehicles')->name('admin.vehicles.')->group(function () {
            Route::middleware('permission:vehicles.reports')->group(function () {
                Route::get('/cost-report', [VehicleCostReportController::class, 'show'])->name('cost-report');
                Route::get('/cost-report/csv', [VehicleCostReportController::class, 'csv'])->middleware('throttle:vehicle-exports')->name('cost-report.csv');
            });

            Route::middleware('permission:vehicles.view|vehicles.manage')->group(function () {
                Route::get('/', [VehicleController::class, 'index'])->name('index');
                Route::get('/summary', [VehicleController::class, 'summary'])->name('summary');
                Route::get('/collector-options', [VehicleController::class, 'collectorOptions'])->name('collector-options');
                Route::get('/{vehicle}', [VehicleController::class, 'show'])->whereNumber('vehicle')->withTrashed()->name('show');
                Route::get('/{vehicle}/availability', [VehicleController::class, 'availability'])->whereNumber('vehicle')->name('availability');
                Route::get('/{vehicle}/assignments', [VehicleController::class, 'assignments'])->whereNumber('vehicle')->withTrashed()->name('assignments');
                Route::get('/{vehicle}/documents', [VehicleRecordsController::class, 'documents'])->whereNumber('vehicle')->withTrashed()->name('documents');
                Route::get('/{vehicle}/documents/{document}/download', [VehicleRecordsController::class, 'downloadDocument'])
                    ->whereNumber(['vehicle', 'document'])->withTrashed()->middleware('throttle:vehicle-exports')->name('documents.download');
                Route::get('/{vehicle}/maintenance', [VehicleRecordsController::class, 'maintenance'])->whereNumber('vehicle')->withTrashed()->name('maintenance');
                Route::get('/{vehicle}/fuel-logs', [VehicleRecordsController::class, 'fuelLogs'])->whereNumber('vehicle')->withTrashed()->name('fuel-logs');
                Route::get('/{vehicle}/usage-logs', [VehicleRecordsController::class, 'usageLogs'])->whereNumber('vehicle')->withTrashed()->name('usage-logs');
            });

            Route::middleware('permission:vehicles.manage')->group(function () {
                Route::post('/', [VehicleController::class, 'store'])->middleware('throttle:vehicle-uploads')->name('store');
                Route::put('/{vehicle}', [VehicleController::class, 'update'])->whereNumber('vehicle')->middleware('throttle:vehicle-uploads')->name('update');
                Route::patch('/{vehicle}/status', [VehicleController::class, 'status'])->whereNumber('vehicle')->name('status');
                Route::patch('/{vehicle}/archive', [VehicleController::class, 'archive'])->whereNumber('vehicle')->name('archive');
                Route::patch('/{vehicle}/restore', [VehicleController::class, 'restore'])->whereNumber('vehicle')->withTrashed()->name('restore');
                Route::patch('/{vehicle}/retire', [VehicleController::class, 'retire'])->whereNumber('vehicle')->name('retire');
                Route::post('/{vehicle}/assign', [VehicleController::class, 'assign'])->whereNumber('vehicle')->name('assign');
                Route::patch('/{vehicle}/release', [VehicleController::class, 'release'])->whereNumber('vehicle')->name('release');

                Route::post('/{vehicle}/documents', [VehicleRecordsController::class, 'storeDocument'])->whereNumber('vehicle')->middleware('throttle:vehicle-uploads')->name('documents.store');
                Route::post('/{vehicle}/documents/{document}/renew', [VehicleRecordsController::class, 'renewDocument'])->whereNumber(['vehicle', 'document'])->middleware('throttle:vehicle-uploads')->name('documents.renew');
                Route::patch('/{vehicle}/documents/{document}/archive', [VehicleRecordsController::class, 'archiveDocument'])->whereNumber(['vehicle', 'document'])->name('documents.archive');

                Route::post('/{vehicle}/maintenance', [VehicleRecordsController::class, 'storeMaintenance'])->whereNumber('vehicle')->name('maintenance.store');
                Route::patch('/{vehicle}/maintenance/{record}/start', [VehicleRecordsController::class, 'startMaintenance'])->whereNumber(['vehicle', 'record'])->name('maintenance.start');
                Route::patch('/{vehicle}/maintenance/{record}/complete', [VehicleRecordsController::class, 'completeMaintenance'])->whereNumber(['vehicle', 'record'])->name('maintenance.complete');
                Route::patch('/{vehicle}/maintenance/{record}/cancel', [VehicleRecordsController::class, 'cancelMaintenance'])->whereNumber(['vehicle', 'record'])->name('maintenance.cancel');

                Route::post('/{vehicle}/fuel-logs', [VehicleRecordsController::class, 'storeFuel'])->whereNumber('vehicle')->middleware('throttle:vehicle-uploads')->name('fuel-logs.store');
                Route::patch('/{vehicle}/fuel-logs/{log}/void', [VehicleRecordsController::class, 'voidFuel'])->whereNumber(['vehicle', 'log'])->name('fuel-logs.void');
                Route::post('/{vehicle}/usage-logs', [VehicleRecordsController::class, 'storeUsage'])->whereNumber('vehicle')->name('usage-logs.store');
                Route::patch('/{vehicle}/usage-logs/{log}/end', [VehicleRecordsController::class, 'endUsage'])->whereNumber(['vehicle', 'log'])->name('usage-logs.end');
                Route::patch('/{vehicle}/usage-logs/{log}/void', [VehicleRecordsController::class, 'voidUsage'])->whereNumber(['vehicle', 'log'])->name('usage-logs.void');
            });
        });

        // The collector's own current vehicle (STEP 12).
        Route::prefix('collector/vehicle')->name('collector.vehicle.')->middleware('permission:vehicles.log-usage')->group(function () {
            Route::get('/', [CollectorVehicleController::class, 'show'])->name('show');
            Route::get('/logs', [CollectorVehicleController::class, 'logs'])->name('logs');
            Route::post('/fuel-logs', [CollectorVehicleController::class, 'storeFuel'])->middleware('throttle:vehicle-uploads')->name('fuel-logs.store');
            Route::patch('/fuel-logs/{log}', [CollectorVehicleController::class, 'correctFuel'])->whereNumber('log')->name('fuel-logs.correct');
            Route::post('/trips', [CollectorVehicleController::class, 'startTrip'])->name('trips.start');
            Route::patch('/trips/{log}/end', [CollectorVehicleController::class, 'endTrip'])->whereNumber('log')->name('trips.end');
            Route::patch('/trips/{log}', [CollectorVehicleController::class, 'correctTrip'])->whereNumber('log')->name('trips.correct');
        });

        // --- Collection routes (STEP 13) ----------------------------------------
        // Position updates and the 20–30 s polling have their own limits instead of the general `api` one.
        // Staff: plan, assign and follow routes. Fixed paths come before /{collection_route}.
        Route::prefix('admin/collection-routes')->name('admin.collection-routes.')->middleware('permission:routes.manage')->group(function () {
            Route::get('/', [CollectionRouteController::class, 'index'])->name('index');
            Route::get('/unrouted', [CollectionRouteController::class, 'unrouted'])->name('unrouted');
            Route::get('/statistics', [CollectionRouteController::class, 'statistics'])->name('statistics');
            Route::get('/templates', [RouteTemplateController::class, 'index'])->name('templates.index');
            Route::post('/templates', [RouteTemplateController::class, 'store'])->name('templates.store');
            Route::put('/templates/{route_template}', [RouteTemplateController::class, 'update'])->whereNumber('route_template')->name('templates.update');
            Route::post('/templates/{route_template}/generate', [RouteTemplateController::class, 'generate'])->whereNumber('route_template')->name('templates.generate');
            Route::post('/', [CollectionRouteController::class, 'store'])->name('store');
            Route::get('/{collection_route}', [CollectionRouteController::class, 'show'])->whereNumber('collection_route')->name('show');
            Route::put('/{collection_route}', [CollectionRouteController::class, 'update'])->whereNumber('collection_route')->name('update');
            Route::get('/{collection_route}/optimize', [CollectionRouteController::class, 'optimize'])->whereNumber('collection_route')->name('optimize');
            Route::patch('/{collection_route}/reorder', [CollectionRouteController::class, 'reorder'])->whereNumber('collection_route')->name('reorder');
            Route::patch('/{collection_route}/assign', [CollectionRouteController::class, 'assign'])->whereNumber('collection_route')->name('assign');
            Route::patch('/{collection_route}/cancel', [CollectionRouteController::class, 'cancel'])->whereNumber('collection_route')->name('cancel');
            Route::get('/{collection_route}/progress', [CollectionRouteController::class, 'progress'])->whereNumber('collection_route')->name('progress');
            Route::get('/{collection_route}/live', [CollectionRouteController::class, 'live'])->whereNumber('collection_route')
                ->withoutMiddleware('throttle:api')->middleware('throttle:route-live')->name('live');
        });

        // Collectors: own routes only (CollectionRoutePolicy: 404 for others').
        Route::prefix('collector/routes')->name('collector.routes.')->middleware('permission:routes.view-assigned')->group(function () {
            Route::get('/', [CollectorRouteController::class, 'index'])->name('index');
            Route::get('/{collection_route}', [CollectorRouteController::class, 'show'])->whereNumber('collection_route')->name('show');
            Route::patch('/{collection_route}/start', [CollectorRouteController::class, 'start'])->whereNumber('collection_route')->name('start');
            // One stop button (multipart for collected / partial: weight + photo).
            Route::post('/{collection_route}/stops/{stop}', [CollectorRouteController::class, 'stop'])->whereNumber(['collection_route', 'stop'])
                ->middleware('throttle:collection-requests')->name('stops.update');
            Route::post('/{collection_route}/finish', [CollectorRouteController::class, 'finish'])->whereNumber('collection_route')->name('finish');
            Route::post('/{collection_route}/position', [CollectorRouteController::class, 'position'])->whereNumber('collection_route')
                ->withoutMiddleware('throttle:api')->middleware('throttle:route-positions')->name('position');
            Route::delete('/{collection_route}/position', [CollectorRouteController::class, 'stopSharing'])->whereNumber('collection_route')->name('position.destroy');
        });

        // Residents: tracking of one own pickup (404 for others').
        Route::get('/collection-requests/{collection_request}/tracking', [CollectionTrackingController::class, 'show'])
            ->whereNumber('collection_request')->middleware('permission:pickups.create')
            ->withoutMiddleware('throttle:api')->middleware('throttle:route-live')->name('collection-requests.tracking');

        // --- Smart bins (STEP 14) -----------------------------------------------
        // People enter every value. Fixed paths come before /{smart_bin}. Staff see archived bins too.
        Route::prefix('admin/smart-bins')->name('admin.smart-bins.')->middleware('permission:smart-bins.manage')->group(function () {
            Route::get('/', [SmartBinController::class, 'index'])->name('index');
            Route::get('/summary', [SmartBinController::class, 'summary'])->name('summary');
            Route::get('/map', [SmartBinController::class, 'map'])->name('map');
            Route::get('/nearby-check', [SmartBinController::class, 'nearbyCheck'])->name('nearby-check');
            Route::get('/problem-reports', [SmartBinRecordsController::class, 'allProblems'])->name('problem-reports.index');
            Route::patch('/problem-reports/{report}/status', [SmartBinRecordsController::class, 'problemStatus'])->whereNumber('report')->name('problem-reports.status');
            Route::post('/problem-reports/{report}/maintenance', [SmartBinRecordsController::class, 'problemToMaintenance'])->whereNumber('report')->name('problem-reports.maintenance');
            Route::post('/', [SmartBinController::class, 'store'])->middleware('throttle:smart-bin-uploads')->name('store');

            Route::get('/{smart_bin}', [SmartBinController::class, 'show'])->whereNumber('smart_bin')->withTrashed()->name('show');
            Route::put('/{smart_bin}', [SmartBinController::class, 'update'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-uploads')->name('update');
            Route::patch('/{smart_bin}/status', [SmartBinController::class, 'status'])->whereNumber('smart_bin')->name('status');
            Route::patch('/{smart_bin}/archive', [SmartBinController::class, 'archive'])->whereNumber('smart_bin')->name('archive');
            Route::patch('/{smart_bin}/restore', [SmartBinController::class, 'restore'])->whereNumber('smart_bin')->withTrashed()->name('restore');

            Route::get('/{smart_bin}/readings', [SmartBinRecordsController::class, 'readings'])->whereNumber('smart_bin')->withTrashed()->name('readings.index');
            Route::get('/{smart_bin}/readings/export', [SmartBinRecordsController::class, 'export'])->whereNumber('smart_bin')->withTrashed()->middleware('throttle:vehicle-exports')->name('readings.export');
            Route::post('/{smart_bin}/readings', [SmartBinRecordsController::class, 'storeReading'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-updates')->name('readings.store');
            Route::post('/{smart_bin}/emptied', [SmartBinRecordsController::class, 'emptied'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-updates')->name('emptied');

            Route::get('/{smart_bin}/overflow-events', [SmartBinRecordsController::class, 'overflowEvents'])->whereNumber('smart_bin')->withTrashed()->name('overflow-events.index');
            Route::patch('/{smart_bin}/overflow-events/{event}/resolve', [SmartBinRecordsController::class, 'resolveOverflow'])->whereNumber(['smart_bin', 'event'])->withTrashed()->name('overflow-events.resolve');

            Route::get('/{smart_bin}/maintenance', [SmartBinRecordsController::class, 'maintenance'])->whereNumber('smart_bin')->withTrashed()->name('maintenance.index');
            Route::post('/{smart_bin}/maintenance', [SmartBinRecordsController::class, 'storeMaintenance'])->whereNumber('smart_bin')->name('maintenance.store');
            Route::patch('/{smart_bin}/maintenance/{record}/start', [SmartBinRecordsController::class, 'startMaintenance'])->whereNumber(['smart_bin', 'record'])->name('maintenance.start');
            Route::patch('/{smart_bin}/maintenance/{record}/complete', [SmartBinRecordsController::class, 'completeMaintenance'])->whereNumber(['smart_bin', 'record'])->withTrashed()->name('maintenance.complete');
            Route::patch('/{smart_bin}/maintenance/{record}/cancel', [SmartBinRecordsController::class, 'cancelMaintenance'])->whereNumber(['smart_bin', 'record'])->withTrashed()->name('maintenance.cancel');

            Route::get('/{smart_bin}/problem-reports', [SmartBinRecordsController::class, 'problems'])->whereNumber('smart_bin')->withTrashed()->name('problem-reports.bin');
            Route::post('/{smart_bin}/problem-reports', [SmartBinRecordsController::class, 'storeProblem'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-uploads')->name('problem-reports.store');
        });

        // Collectors (and staff): bins in use; level, emptied and problem reports only.
        Route::prefix('collector/smart-bins')->name('collector.smart-bins.')->middleware('permission:smart-bins.update-level')->group(function () {
            Route::get('/', [CollectorSmartBinController::class, 'index'])->name('index');
            Route::get('/nearby', [CollectorSmartBinController::class, 'nearby'])->name('nearby');
            Route::get('/quick', [CollectorBinWorkController::class, 'quick'])->name('quick');
            Route::get('/{smart_bin}', [CollectorSmartBinController::class, 'show'])->whereNumber('smart_bin')->name('show');
            Route::post('/{smart_bin}/readings', [CollectorSmartBinController::class, 'reading'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-updates')->name('readings.store');
            Route::post('/{smart_bin}/emptied', [CollectorSmartBinController::class, 'emptied'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-updates')->name('emptied');
            Route::post('/{smart_bin}/problem-reports', [CollectorSmartBinController::class, 'problem'])->whereNumber('smart_bin')->middleware('throttle:smart-bin-uploads')->name('problem-reports.store');
        });

        // --- Bin monitoring (STEP 15) --------------------------------------------
        // Collectors: check residents' reports at the bin, and their inspections.
        Route::prefix('collector')->name('collector.')->middleware('permission:smart-bins.update-level')->group(function () {
            Route::get('/bin-reports', [CollectorBinWorkController::class, 'reports'])->name('bin-reports.index');
            Route::post('/bin-reports/{report}/confirm', [CollectorBinWorkController::class, 'confirm'])->whereNumber('report')->middleware('throttle:smart-bin-updates')->name('bin-reports.confirm');
            Route::post('/bin-reports/{report}/reject', [CollectorBinWorkController::class, 'reject'])->whereNumber('report')->middleware('throttle:smart-bin-updates')->name('bin-reports.reject');
            Route::get('/bin-inspections', [CollectorBinWorkController::class, 'inspections'])->name('bin-inspections.index');
            Route::post('/bin-inspections/{inspection}/complete', [CollectorBinWorkController::class, 'complete'])->whereNumber('inspection')->middleware('throttle:smart-bin-uploads')->name('bin-inspections.complete');
            Route::post('/bin-inspections/{inspection}/skip', [CollectorBinWorkController::class, 'skip'])->whereNumber('inspection')->name('bin-inspections.skip');
        });

        // Staff: the monitoring dashboard, report review, estimates, schedules and inspections.
        Route::prefix('admin')->name('admin.')->middleware('permission:smart-bins.manage')->group(function () {
            Route::get('/bin-monitoring', [BinMonitoringController::class, 'overview'])->name('bin-monitoring.overview');
            Route::get('/bin-monitoring/summary', [BinMonitoringController::class, 'summary'])->name('bin-monitoring.summary');
            Route::get('/bin-monitoring/attention', [BinMonitoringController::class, 'attention'])->name('bin-monitoring.attention');
            Route::get('/bin-monitoring/map', [BinMonitoringController::class, 'map'])->name('bin-monitoring.map');
            Route::get('/bin-reports', [BinMonitoringController::class, 'reports'])->name('bin-reports.index');
            Route::get('/bin-reports/{report}', [BinMonitoringController::class, 'report'])->whereNumber('report')->name('bin-reports.show');
            Route::post('/bin-reports/{report}/confirm', [BinMonitoringController::class, 'confirm'])->whereNumber('report')->name('bin-reports.confirm');
            Route::post('/bin-reports/{report}/reject', [BinMonitoringController::class, 'reject'])->whereNumber('report')->name('bin-reports.reject');
            Route::get('/bin-estimates', [BinMonitoringController::class, 'estimates'])->name('bin-estimates.index');
            Route::get('/bin-estimates/accuracy', [BinMonitoringController::class, 'accuracy'])->name('bin-estimates.accuracy');
            Route::get('/bin-inspection-schedules', [BinMonitoringController::class, 'schedules'])->name('bin-inspection-schedules.index');
            Route::post('/bin-inspection-schedules', [BinMonitoringController::class, 'storeSchedules'])->name('bin-inspection-schedules.store');
            Route::patch('/bin-inspection-schedules/{schedule}', [BinMonitoringController::class, 'updateSchedule'])->whereNumber('schedule')->name('bin-inspection-schedules.update');
            Route::get('/bin-inspections', [BinMonitoringController::class, 'inspectionList'])->name('bin-inspections.index');
            Route::post('/bin-inspections/{inspection}/complete', [BinMonitoringController::class, 'completeInspection'])->whereNumber('inspection')->name('bin-inspections.complete');
            Route::post('/bin-inspections/{inspection}/skip', [BinMonitoringController::class, 'skipInspection'])->whereNumber('inspection')->name('bin-inspections.skip');
            Route::post('/bin-inspections/{inspection}/cleaning', [BinMonitoringController::class, 'scheduleCleaning'])->whereNumber('inspection')->name('bin-inspections.cleaning');
        });

        // --- Smart bin alerts and bin collection tasks (STEP 16) -------------------------
        Route::prefix('admin')->name('admin.')->middleware('permission:smart-bins.manage')->group(function () {
            Route::get('/smart-bin-alerts', [BinAlertController::class, 'index'])->name('smart-bin-alerts.index');
            Route::get('/smart-bin-alerts/summary', [BinAlertController::class, 'summary'])->name('smart-bin-alerts.summary');
            Route::get('/smart-bin-alerts/preferences', [BinAlertController::class, 'preferences'])->name('smart-bin-alerts.preferences');
            Route::put('/smart-bin-alerts/preferences', [BinAlertController::class, 'savePreferences'])->name('smart-bin-alerts.preferences.save');
            Route::post('/smart-bin-alerts/acknowledge', [BinAlertController::class, 'acknowledgeMany'])->name('smart-bin-alerts.acknowledge-many');
            Route::patch('/smart-bin-alerts/{alert}/acknowledge', [BinAlertController::class, 'acknowledge'])->whereNumber('alert')->name('smart-bin-alerts.acknowledge');
            Route::patch('/smart-bin-alerts/{alert}/resolve', [BinAlertController::class, 'resolve'])->whereNumber('alert')->name('smart-bin-alerts.resolve');

            Route::get('/bin-collection-tasks', [BinTaskController::class, 'index'])->name('bin-collection-tasks.index');
            Route::get('/bin-collection-tasks/options', [BinTaskController::class, 'options'])->name('bin-collection-tasks.options');
            Route::post('/bin-collection-tasks', [BinTaskController::class, 'store'])->name('bin-collection-tasks.store');
            Route::get('/bin-collection-tasks/{task}', [BinTaskController::class, 'show'])->whereNumber('task')->name('bin-collection-tasks.show');
            Route::patch('/bin-collection-tasks/{task}/approve', [BinTaskController::class, 'approve'])->whereNumber('task')->name('bin-collection-tasks.approve');
            Route::patch('/bin-collection-tasks/{task}/assign', [BinTaskController::class, 'assign'])->whereNumber('task')->name('bin-collection-tasks.assign');
            Route::post('/bin-collection-tasks/{task}/route', [BinTaskController::class, 'addToRoute'])->whereNumber('task')->name('bin-collection-tasks.route');
            Route::patch('/bin-collection-tasks/{task}/cancel', [BinTaskController::class, 'cancel'])->whereNumber('task')->name('bin-collection-tasks.cancel');
        });
        // Collectors: only their own bin tasks.
        Route::prefix('collector/bin-tasks')->name('collector.bin-tasks.')->middleware('permission:smart-bins.update-level')->group(function () {
            Route::get('/', [CollectorBinTaskController::class, 'index'])->name('index');
            Route::post('/{task}/start', [CollectorBinTaskController::class, 'start'])->whereNumber('task')->name('start');
            Route::post('/{task}/complete', [CollectorBinTaskController::class, 'complete'])->whereNumber('task')->middleware('throttle:smart-bin-uploads')->name('complete');
            Route::post('/{task}/fail', [CollectorBinTaskController::class, 'fail'])->whereNumber('task')->name('fail');
        });

        // Residents: public bins near them and their own "bin is full" reports.
        Route::middleware('permission:smart-bins.report')->group(function () {
            Route::get('/bins', [ResidentBinController::class, 'index'])->name('bins.index');
            Route::get('/bins/{smart_bin}', [ResidentBinController::class, 'show'])->whereNumber('smart_bin')->name('bins.show');
            Route::post('/bins/{smart_bin}/reports', [ResidentBinController::class, 'store'])->whereNumber('smart_bin')->middleware('throttle:bin-reports')->name('bins.reports.store');
            Route::get('/bin-reports', [ResidentBinController::class, 'mine'])->name('bin-reports.index');
            Route::get('/bin-reports/{entry}', [ResidentBinController::class, 'showMine'])->whereNumber('entry')->name('bin-reports.show');
        });

        // Planned modules: gated by role permissions now, answer 501 until built.
        // Residents create pickups, agents see assigned ones, admins manage all.
        Route::get('/pickup-requests', [PickupRequestController::class, 'index'])
            ->middleware('permission:pickups.create|pickups.view-assigned|pickups.manage')->name('pickup-requests.index');
        // --- Recycling centers (STEP 17) -----------------------------------------
        // Signed in: verified, active centers with public fields only (same address as before).
        Route::get('/recycling-centers', [RecyclingCenterController::class, 'index'])->name('recycling-centers.index');
        Route::get('/recycling-centers/map', [RecyclingCenterController::class, 'map'])->name('recycling-centers.map');
        Route::get('/recycling-centers/{center}', [RecyclingCenterController::class, 'show'])->whereNumber('center')->name('recycling-centers.show');
        Route::get('/recycling-centers/{center}/reviews', [RecyclingCenterController::class, 'reviews'])->whereNumber('center')->name('recycling-centers.reviews');
        // Residents: their own review (only after the center received their waste).
        Route::middleware(['permission:collections.view-own', 'throttle:center-reviews'])->group(function () {
            Route::post('/recycling-centers/{center}/reviews', [CenterReviewController::class, 'store'])->whereNumber('center')->name('recycling-centers.reviews.store');
            Route::put('/recycling-centers/{center}/reviews/{review}', [CenterReviewController::class, 'update'])->whereNumber(['center', 'review'])->name('recycling-centers.reviews.update');
            Route::delete('/recycling-centers/{center}/reviews/{review}', [CenterReviewController::class, 'destroy'])->whereNumber(['center', 'review'])->name('recycling-centers.reviews.destroy');
        });
        // Processing records (same address as before): admins and report viewers all, managers their own.
        Route::get('/recycling-records', [RecyclingRecordController::class, 'index'])
            ->middleware('permission:recycling-records.view|reports.view')->name('recycling-records.index');

        // --- Recycling submissions (STEP 18) -----------------------------------------
        // Residents (recycling.submit): their own submissions only; others answer 404.
        Route::prefix('recycling')->name('recycling.')->middleware('permission:recycling.submit')->group(function () {
            Route::get('/materials', [RecyclingSubmissionController::class, 'materials'])->name('materials');
            Route::post('/center-suggestions', [RecyclingSubmissionController::class, 'suggestCenters'])->middleware('throttle:recycling-submissions')->name('center-suggestions');
            Route::get('/statistics', [RecyclingSubmissionController::class, 'statistics'])->name('statistics');
            Route::get('/export', [RecyclingSubmissionController::class, 'export'])->middleware('throttle:recycling-exports')->name('export');
            Route::get('/submissions', [RecyclingSubmissionController::class, 'index'])->name('submissions.index');
            Route::post('/submissions', [RecyclingSubmissionController::class, 'store'])->middleware('throttle:recycling-submissions')->name('submissions.store');
            Route::get('/submissions/{submission}', [RecyclingSubmissionController::class, 'show'])->whereNumber('submission')->name('submissions.show');
            Route::put('/submissions/{submission}', [RecyclingSubmissionController::class, 'update'])->whereNumber('submission')->middleware('throttle:recycling-submissions')->name('submissions.update');
            Route::post('/submissions/{submission}/submit', [RecyclingSubmissionController::class, 'submit'])->whereNumber('submission')->name('submissions.submit');
            Route::post('/submissions/{submission}/cancel', [RecyclingSubmissionController::class, 'cancel'])->whereNumber('submission')->name('submissions.cancel');
            Route::post('/submissions/{submission}/items/{item}/photos', [RecyclingSubmissionController::class, 'addPhoto'])->whereNumber(['submission', 'item'])->middleware('throttle:recycling-photos')->name('submissions.photos.store');
            Route::delete('/submissions/{submission}/photos/{photo}', [RecyclingSubmissionController::class, 'deletePhoto'])->whereNumber(['submission', 'photo'])->name('submissions.photos.destroy');
        });

        // Managers: only their own centers (another center answers 404).
        Route::prefix('recycling-center')->name('recycling-center.')->middleware('permission:recycling-center.manage-own')->group(function () {
            // STEP 18: submissions to the manager's own centers (fixed paths before {submission}).
            Route::get('/submissions', [CenterSubmissionController::class, 'index'])->middleware('permission:incoming-waste.view')->name('submissions.index');
            Route::get('/submissions/find', [CenterSubmissionController::class, 'find'])->middleware(['permission:incoming-waste.view', 'throttle:recycling-code-search'])->name('submissions.find');
            Route::get('/submissions/statistics', [CenterSubmissionController::class, 'statistics'])->middleware(['permission:recycling-records.view', 'throttle:recycling-exports'])->name('submissions.statistics');
            Route::get('/submissions/{submission}', [CenterSubmissionController::class, 'show'])->whereNumber('submission')->middleware('permission:incoming-waste.view')->name('submissions.show');
            Route::get('/submissions/{submission}/guides', [CenterSubmissionController::class, 'guides'])->whereNumber('submission')->middleware('permission:incoming-waste.view')->name('submissions.guides');
            Route::post('/submissions/{submission}/accept', [CenterSubmissionController::class, 'accept'])->whereNumber('submission')->middleware('permission:recycling.record')->name('submissions.accept');
            Route::post('/submissions/{submission}/reject', [CenterSubmissionController::class, 'reject'])->whereNumber('submission')->middleware('permission:recycling.record')->name('submissions.reject');
            Route::post('/submissions/{submission}/receive', [CenterSubmissionController::class, 'receive'])->whereNumber('submission')->middleware('permission:recycling.record')->name('submissions.receive');
            Route::put('/submissions/{submission}/items', [CenterSubmissionController::class, 'items'])->whereNumber('submission')->middleware('permission:recycling.record')->name('submissions.items');
            Route::post('/submissions/{submission}/items/{item}/photos', [CenterSubmissionController::class, 'addPhoto'])->whereNumber(['submission', 'item'])->middleware(['permission:recycling.record', 'throttle:recycling-photos'])->name('submissions.photos.store');
            Route::post('/submissions/{submission}/complete', [CenterSubmissionController::class, 'complete'])->whereNumber('submission')->middleware(['permission:recycling.record', 'permission:processing.update-status'])->name('submissions.complete');

            Route::get('/', [ManagerRecyclingCenterController::class, 'index'])->name('index');
            Route::post('/', [ManagerRecyclingCenterController::class, 'store'])->middleware('throttle:smart-bin-uploads')->name('apply');
            Route::get('/{center}', [ManagerRecyclingCenterController::class, 'show'])->whereNumber('center')->name('show');
            Route::put('/{center}', [ManagerRecyclingCenterController::class, 'update'])->whereNumber('center')->middleware('throttle:smart-bin-uploads')->name('update');
            Route::put('/{center}/hours', [ManagerRecyclingCenterController::class, 'hours'])->whereNumber('center')->name('hours');
            Route::post('/{center}/special-hours', [ManagerRecyclingCenterController::class, 'special'])->whereNumber('center')->name('special-hours.store');
            Route::delete('/{center}/special-hours/{special}', [ManagerRecyclingCenterController::class, 'deleteSpecial'])->whereNumber(['center', 'special'])->name('special-hours.destroy');
            Route::put('/{center}/materials', [ManagerRecyclingCenterController::class, 'materials'])->whereNumber('center')->name('materials');
            Route::patch('/{center}/status', [ManagerRecyclingCenterController::class, 'status'])->whereNumber('center')->name('status');
            Route::get('/{center}/capacity', [ManagerRecyclingCenterController::class, 'capacity'])->whereNumber('center')->name('capacity');
            Route::get('/{center}/incoming', [ManagerRecyclingCenterController::class, 'incoming'])->whereNumber('center')->middleware('permission:incoming-waste.view')->name('incoming');
            Route::get('/{center}/records', [ManagerRecyclingCenterController::class, 'recordList'])->whereNumber('center')->middleware('permission:recycling-records.view')->name('records.index');
            Route::post('/{center}/records', [ManagerRecyclingCenterController::class, 'receive'])->whereNumber('center')->middleware('permission:recycling.record')->name('records.store');
            Route::patch('/{center}/records/{record}/status', [ManagerRecyclingCenterController::class, 'move'])->whereNumber(['center', 'record'])->middleware('permission:processing.update-status')->name('records.status');
            Route::get('/{center}/statistics', [ManagerRecyclingCenterController::class, 'statistics'])->whereNumber('center')->middleware(['permission:recycling-records.view', 'throttle:vehicle-exports'])->name('statistics');
            Route::get('/{center}/reviews', [ManagerRecyclingCenterController::class, 'reviewList'])->whereNumber('center')->name('reviews.index');
            Route::post('/{center}/reviews/{review}/reply', [ManagerRecyclingCenterController::class, 'reply'])->whereNumber(['center', 'review'])->name('reviews.reply');
            Route::post('/{center}/reviews/{review}/report', [ManagerRecyclingCenterController::class, 'report'])->whereNumber(['center', 'review'])->name('reviews.report');
        });

        // Admins: every center, verification, managers, approvals, archive, moderation, statistics.
        Route::prefix('admin')->name('admin.')->middleware('permission:recycling-centers.manage')->group(function () {
            Route::get('/recycling-centers', [AdminRecyclingCenterController::class, 'index'])->name('recycling-centers.index');
            Route::post('/recycling-centers', [AdminRecyclingCenterController::class, 'store'])->middleware('throttle:smart-bin-uploads')->name('recycling-centers.store');
            Route::get('/recycling-centers/managers', [AdminRecyclingCenterController::class, 'managers'])->name('recycling-centers.managers');
            Route::get('/recycling-centers/reviews', [AdminRecyclingCenterController::class, 'reviewList'])->name('recycling-centers.reviews.index');
            Route::patch('/recycling-centers/reviews/{review}/hide', [AdminRecyclingCenterController::class, 'hideReview'])->whereNumber('review')->name('recycling-centers.reviews.hide');
            Route::patch('/recycling-centers/reviews/{review}/unhide', [AdminRecyclingCenterController::class, 'unhideReview'])->whereNumber('review')->name('recycling-centers.reviews.unhide');
            Route::get('/recycling-centers/statistics', [AdminRecyclingCenterController::class, 'statistics'])->middleware('throttle:vehicle-exports')->name('recycling-centers.statistics');
            Route::get('/recycling-centers/{center}', [AdminRecyclingCenterController::class, 'show'])->whereNumber('center')->name('recycling-centers.show');
            Route::put('/recycling-centers/{center}', [AdminRecyclingCenterController::class, 'update'])->whereNumber('center')->name('recycling-centers.update');
            Route::patch('/recycling-centers/{center}/verify', [AdminRecyclingCenterController::class, 'verify'])->whereNumber('center')->name('recycling-centers.verify');
            Route::patch('/recycling-centers/{center}/reject', [AdminRecyclingCenterController::class, 'reject'])->whereNumber('center')->name('recycling-centers.reject');
            Route::patch('/recycling-centers/{center}/manager', [AdminRecyclingCenterController::class, 'manager'])->whereNumber('center')->name('recycling-centers.manager');
            Route::patch('/recycling-centers/{center}/changes', [AdminRecyclingCenterController::class, 'changes'])->whereNumber('center')->name('recycling-centers.changes');
            Route::patch('/recycling-centers/{center}/materials/{material}', [AdminRecyclingCenterController::class, 'material'])->whereNumber(['center', 'material'])->name('recycling-centers.material');
            Route::patch('/recycling-centers/{center}/archive', [AdminRecyclingCenterController::class, 'archive'])->whereNumber('center')->name('recycling-centers.archive');
            Route::patch('/recycling-centers/{center}/restore', [AdminRecyclingCenterController::class, 'restore'])->whereNumber('center')->name('recycling-centers.restore');
            Route::patch('/recycling-records/{record}/correct', [AdminRecyclingCenterController::class, 'correct'])->whereNumber('record')->name('recycling-records.correct');
            // STEP 18: recycling submissions (fixed paths before {submission}).
            Route::get('/recycling/submissions', [AdminRecyclingController::class, 'index'])->name('recycling.submissions.index');
            Route::get('/recycling/statistics', [AdminRecyclingController::class, 'statistics'])->middleware('throttle:recycling-exports')->name('recycling.statistics');
            Route::get('/recycling/accuracy', [AdminRecyclingController::class, 'accuracy'])->name('recycling.accuracy');
            Route::get('/recycling/grading-guides', [AdminRecyclingController::class, 'guides'])->name('recycling.guides.index');
            Route::post('/recycling/grading-guides', [AdminRecyclingController::class, 'storeGuide'])->middleware('throttle:recycling-photos')->name('recycling.guides.store');
            Route::delete('/recycling/grading-guides/{guide}', [AdminRecyclingController::class, 'destroyGuide'])->whereNumber('guide')->name('recycling.guides.destroy');
            Route::get('/recycling/submissions/{submission}', [AdminRecyclingController::class, 'show'])->whereNumber('submission')->name('recycling.submissions.show');
            Route::patch('/recycling/items/{item}/correct', [AdminRecyclingController::class, 'correct'])->whereNumber('item')->name('recycling.items.correct');
        });
        // --- Waste bank: material prices (STEP 19 Part A) ------------------------------
        // Everyone signed in: today's prices, the 30-day chart and the calculator (an estimate).
        Route::prefix('material-prices')->name('material-prices.')->middleware('permission:profile.manage')->group(function () {
            Route::get('/', [MaterialPriceController::class, 'today'])->name('today');
            Route::get('/history', [MaterialPriceController::class, 'history'])->name('history');
            Route::get('/estimate', [MaterialPriceController::class, 'estimate'])->name('estimate');
        });
        // Managers suggest prices for their own centers only.
        Route::prefix('recycling-center/price-suggestions')->name('recycling-center.price-suggestions.')->middleware('permission:material-prices.suggest')->group(function () {
            Route::get('/', [CenterPriceSuggestionController::class, 'index'])->name('index');
            Route::post('/', [CenterPriceSuggestionController::class, 'store'])->middleware('throttle:recycling-submissions')->name('store');
        });
        // Admins: every price, add, CSV import (preview, then all or nothing), suggestions, cancel.
        Route::prefix('admin/material-prices')->name('admin.material-prices.')->middleware('permission:material-prices.manage')->group(function () {
            Route::get('/', [AdminMaterialPriceController::class, 'index'])->name('index');
            Route::post('/', [AdminMaterialPriceController::class, 'store'])->name('store');
            Route::get('/suggestions', [AdminMaterialPriceController::class, 'suggestions'])->name('suggestions');
            Route::post('/import', [AdminMaterialPriceController::class, 'import'])->middleware('throttle:recycling-photos')->name('import');
            Route::post('/from-estimates', [AdminMaterialPriceController::class, 'fromEstimates'])->name('from-estimates');
            Route::put('/{price}', [AdminMaterialPriceController::class, 'update'])->whereNumber('price')->name('update');
            Route::post('/{price}/approve', [AdminMaterialPriceController::class, 'approve'])->whereNumber('price')->name('approve');
            Route::post('/{price}/reject', [AdminMaterialPriceController::class, 'reject'])->whereNumber('price')->name('reject');
            Route::post('/{price}/cancel', [AdminMaterialPriceController::class, 'cancel'])->whereNumber('price')->name('cancel');
        });

        // --- Waste bank (STEP 19 Parts B-D) ---------------------------------------------
        // Residents: their own account only (another resident's record answers 404).
        Route::prefix('waste-bank')->name('waste-bank.')->middleware('permission:waste-bank.view-own')->group(function () {
            Route::get('/', [WasteBankController::class, 'summary'])->name('summary');
            Route::get('/transactions', [WasteBankController::class, 'transactions'])->name('transactions');
            Route::get('/transactions/export', [WasteBankController::class, 'export'])->middleware('throttle:waste-bank-exports')->name('transactions.export');
            Route::get('/deposits', [WasteBankController::class, 'deposits'])->name('deposits.index');
            Route::get('/deposits/{deposit}', [WasteBankController::class, 'deposit'])->whereNumber('deposit')->name('deposits.show');
            // Part C: payouts (waste-bank.redeem to ask for one).
            Route::get('/redemptions', [WasteBankRedemptionController::class, 'index'])->name('redemptions.index');
            Route::get('/redemptions/{redemption}', [WasteBankRedemptionController::class, 'show'])->whereNumber('redemption')->name('redemptions.show');
            Route::post('/redemptions', [WasteBankRedemptionController::class, 'store'])->middleware(['permission:waste-bank.redeem', 'throttle:waste-bank-redemptions'])->name('redemptions.store');
            Route::post('/redemptions/{redemption}/cancel', [WasteBankRedemptionController::class, 'cancel'])->whereNumber('redemption')->middleware('throttle:waste-bank-redemptions')->name('redemptions.cancel');
            Route::post('/redemptions/{redemption}/cash-code', [WasteBankRedemptionController::class, 'cashCode'])->whereNumber('redemption')->middleware(['permission:waste-bank.redeem', 'throttle:waste-bank-cash-codes'])->name('redemptions.cash-code');
            // Part D: monthly statements (PDF).
            Route::get('/statements', [WasteBankStatementController::class, 'index'])->name('statements.index');
            Route::post('/statements', [WasteBankStatementController::class, 'store'])->middleware('throttle:waste-bank-exports')->name('statements.store');
        });
        // Statement download: the owner, or an admin with waste-bank.manage (checked in the controller).
        Route::get('/waste-bank/statements/{statement}/download', [WasteBankStatementController::class, 'download'])->whereNumber('statement')
            ->middleware(['permission:waste-bank.view-own|waste-bank.manage', 'throttle:waste-bank-exports'])->name('waste-bank.statements.download');
        // Center managers: approved cash payouts at their own centers only.
        Route::prefix('recycling-center/redemptions')->name('recycling-center.redemptions.')->middleware('permission:waste-bank.pay-cash')->group(function () {
            Route::get('/', [CenterRedemptionController::class, 'index'])->name('index');
            Route::get('/find', [CenterRedemptionController::class, 'find'])->middleware('throttle:waste-bank-cash-codes')->name('find');
            Route::post('/{redemption}/pay', [CenterRedemptionController::class, 'pay'])->whereNumber('redemption')->middleware('throttle:waste-bank-cash-codes')->name('pay');
        });
        // Admins: totals, accounts, review queues, corrections, adjustments, freezing, check report.
        Route::prefix('admin/waste-bank')->name('admin.waste-bank.')->middleware('permission:waste-bank.manage')->group(function () {
            Route::get('/', [AdminWasteBankController::class, 'summary'])->name('summary');
            Route::get('/accounts', [AdminWasteBankController::class, 'accounts'])->name('accounts.index');
            Route::get('/accounts/{bank}', [AdminWasteBankController::class, 'account'])->whereNumber('bank')->name('accounts.show');
            Route::post('/accounts/{bank}/adjustments', [AdminWasteBankController::class, 'storeAdjustment'])->whereNumber('bank')->name('accounts.adjustments.store');
            Route::post('/accounts/{bank}/freeze', [AdminWasteBankController::class, 'freeze'])->whereNumber('bank')->name('accounts.freeze');
            Route::post('/accounts/{bank}/unfreeze', [AdminWasteBankController::class, 'unfreeze'])->whereNumber('bank')->name('accounts.unfreeze');
            Route::get('/deposits', [AdminWasteBankController::class, 'deposits'])->name('deposits.index');
            Route::get('/deposits/{deposit}', [AdminWasteBankController::class, 'deposit'])->whereNumber('deposit')->name('deposits.show');
            Route::post('/deposits/{deposit}/approve', [AdminWasteBankController::class, 'approveDeposit'])->whereNumber('deposit')->name('deposits.approve');
            Route::post('/deposits/{deposit}/reject', [AdminWasteBankController::class, 'rejectDeposit'])->whereNumber('deposit')->name('deposits.reject');
            Route::post('/deposits/{deposit}/recalculate', [AdminWasteBankController::class, 'recalculateDeposit'])->whereNumber('deposit')->name('deposits.recalculate');
            Route::get('/corrections', [AdminWasteBankController::class, 'corrections'])->name('corrections.index');
            Route::post('/corrections/{correction}/apply', [AdminWasteBankController::class, 'applyCorrection'])->whereNumber('correction')->name('corrections.apply');
            Route::post('/corrections/{correction}/dismiss', [AdminWasteBankController::class, 'dismissCorrection'])->whereNumber('correction')->name('corrections.dismiss');
            Route::get('/adjustments', [AdminWasteBankController::class, 'adjustments'])->name('adjustments.index');
            Route::post('/adjustments/{adjustment}/approve', [AdminWasteBankController::class, 'approveAdjustment'])->whereNumber('adjustment')->name('adjustments.approve');
            Route::post('/adjustments/{adjustment}/reject', [AdminWasteBankController::class, 'rejectAdjustment'])->whereNumber('adjustment')->name('adjustments.reject');
            Route::get('/redemptions', [AdminRedemptionController::class, 'index'])->name('redemptions.index');
            Route::get('/redemptions/{redemption}', [AdminRedemptionController::class, 'show'])->whereNumber('redemption')->name('redemptions.show');
            Route::get('/redemptions/{redemption}/receiver', [AdminRedemptionController::class, 'receiver'])->whereNumber('redemption')->middleware('throttle:waste-bank-cash-codes')->name('redemptions.receiver');
            Route::post('/redemptions/{redemption}/approve', [AdminRedemptionController::class, 'approve'])->whereNumber('redemption')->name('redemptions.approve');
            Route::post('/redemptions/{redemption}/reject', [AdminRedemptionController::class, 'reject'])->whereNumber('redemption')->name('redemptions.reject');
            Route::post('/redemptions/{redemption}/pay', [AdminRedemptionController::class, 'pay'])->whereNumber('redemption')->middleware('throttle:waste-bank-redemptions')->name('redemptions.pay');
            Route::get('/check', [AdminWasteBankController::class, 'check'])->name('check');
            Route::post('/check', [AdminWasteBankController::class, 'runCheck'])->middleware('throttle:waste-bank-exports')->name('check.run');
        });

        // --- Marketplace and reuse board (STEP 20) --------------------------------------
        // marketplace.use: browse, post, manage your own listings, report, appeal, block. Buying is
        // checked in the services (a valid verification or a verified center), not by the permission.
        Route::prefix('marketplace')->name('marketplace.')->middleware('permission:marketplace.use')->group(function () {
            Route::get('/me', [MarketplaceController::class, 'me'])->name('me');
            Route::get('/materials', [MarketplaceController::class, 'materials'])->name('materials');
            Route::get('/reference-price', [MarketplaceController::class, 'referencePrice'])->name('reference-price');
            Route::get('/listings', [MarketplaceController::class, 'index'])->name('listings.index');
            Route::get('/my-listings', [MarketplaceController::class, 'mine'])->name('listings.mine');
            Route::post('/listings', [MarketplaceController::class, 'store'])->middleware('throttle:marketplace-posts')->name('listings.store');
            Route::get('/listings/{listing}', [MarketplaceController::class, 'show'])->whereNumber('listing')->name('listings.show');
            Route::put('/listings/{listing}', [MarketplaceController::class, 'update'])->whereNumber('listing')->middleware('throttle:marketplace-posts')->name('listings.update');
            Route::post('/listings/{listing}/photos', [MarketplaceController::class, 'addPhoto'])->whereNumber('listing')->middleware('throttle:recycling-photos')->name('listings.photos.store');
            Route::delete('/listings/{listing}/photos/{photo}', [MarketplaceController::class, 'deletePhoto'])->whereNumber(['listing', 'photo'])->name('listings.photos.destroy');
            Route::post('/listings/{listing}/{action}', [MarketplaceController::class, 'action'])->whereNumber('listing')->whereIn('action', ['publish', 'resume', 'pause', 'renew', 'remove'])->name('listings.action');
            Route::get('/organizations/{organization}', [MarketplaceController::class, 'organization'])->whereNumber('organization')->name('organizations.show');
            Route::post('/blocks/{user}', [MarketplaceController::class, 'block'])->whereNumber('user')->name('blocks.store');
            Route::delete('/blocks/{user}', [MarketplaceController::class, 'unblock'])->whereNumber('user')->name('blocks.destroy');
        });
        // Reports and appeals: anyone using the marketplace or the reuse board.
        Route::middleware('permission:marketplace.use|reuse.use')->group(function () {
            Route::post('/marketplace/reports', [MarketplaceController::class, 'report'])->middleware('throttle:marketplace-reports')->name('marketplace.reports.store');
            Route::post('/marketplace/actions/{action}/appeal', [MarketplaceController::class, 'appeal'])->whereNumber('action')->middleware('throttle:marketplace-reports')->name('marketplace.actions.appeal');
            // Verified recyclers and NGOs: apply, see your organizations, change their details.
            Route::get('/organizations/verification', [OrganizationVerificationController::class, 'index'])->name('organizations.verification.index');
            Route::post('/organizations/verification', [OrganizationVerificationController::class, 'store'])->middleware('throttle:recycling-photos')->name('organizations.verification.store');
            Route::post('/organizations/{organization}', [OrganizationVerificationController::class, 'update'])->whereNumber('organization')->middleware('throttle:recycling-photos')->name('organizations.update');
        });
        Route::prefix('admin/marketplace')->name('admin.marketplace.')->middleware('permission:organizations.verify')->group(function () {
            Route::get('/verifications', [AdminVerificationController::class, 'index'])->name('verifications.index');
            Route::get('/verifications/{verification}', [AdminVerificationController::class, 'show'])->whereNumber('verification')->name('verifications.show');
            Route::post('/verifications/{verification}/approve', [AdminVerificationController::class, 'approve'])->whereNumber('verification')->name('verifications.approve');
            Route::post('/verifications/{verification}/reject', [AdminVerificationController::class, 'reject'])->whereNumber('verification')->name('verifications.reject');
            Route::post('/verifications/{verification}/revoke', [AdminVerificationController::class, 'revoke'])->whereNumber('verification')->name('verifications.revoke');
        });
        Route::prefix('admin/moderation')->name('admin.moderation.')->middleware('permission:marketplace.moderate')->group(function () {
            Route::get('/queue', [AdminModerationController::class, 'queue'])->name('queue');
            Route::get('/items/{type}/{id}', [AdminModerationController::class, 'item'])->whereNumber('id')->name('items.show');
            Route::post('/items/{type}/{id}/decide', [AdminModerationController::class, 'decide'])->whereNumber('id')->name('items.decide');
            Route::post('/flags/{flag}/review', [AdminModerationController::class, 'reviewFlag'])->whereNumber('flag')->name('flags.review');
            Route::get('/appeals', [AdminModerationController::class, 'appeals'])->name('appeals.index');
            Route::post('/appeals/{appeal}/decide', [AdminModerationController::class, 'decideAppeal'])->whereNumber('appeal')->name('appeals.decide');
            Route::get('/words', [AdminModerationController::class, 'words'])->name('words.index');
            Route::post('/words', [AdminModerationController::class, 'storeWord'])->name('words.store');
            Route::put('/words/{word}', [AdminModerationController::class, 'updateWord'])->whereNumber('word')->name('words.update');
            Route::post('/text-check', [AdminModerationController::class, 'testText'])->name('text-check');
            Route::get('/rules', [AdminModerationController::class, 'rules'])->name('rules');
        });

        Route::get('/feedback', [FeedbackController::class, 'index'])
            ->middleware('permission:feedback.create|reports.view')->name('feedback.index');
    });
});
