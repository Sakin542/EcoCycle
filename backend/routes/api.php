<?php

use App\Http\Controllers\API\AddressController;
use App\Http\Controllers\API\Admin\CleanupAssignmentController as AdminCleanupAssignmentController;
use App\Http\Controllers\API\Admin\CleanupCompletionController;
use App\Http\Controllers\API\Admin\WasteCategoryManagementController;
use App\Http\Controllers\API\Admin\WasteItemManagementController;
use App\Http\Controllers\API\Admin\WasteReportDuplicateController;
use App\Http\Controllers\API\Admin\WasteReportManagementController;
use App\Http\Controllers\API\Admin\WasteReportVerificationController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\CleanupAssignmentController;
use App\Http\Controllers\API\CleanupEvidenceController;
use App\Http\Controllers\API\CollectionAgentController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\EmailVerificationController;
use App\Http\Controllers\API\FeedbackController;
use App\Http\Controllers\API\HealthController;
use App\Http\Controllers\API\LocationController;
use App\Http\Controllers\API\NotificationController;
use App\Http\Controllers\API\PasswordController;
use App\Http\Controllers\API\PickupRequestController;
use App\Http\Controllers\API\ProfileController;
use App\Http\Controllers\API\RecyclingCenterController;
use App\Http\Controllers\API\RecyclingRecordController;
use App\Http\Controllers\API\RewardController;
use App\Http\Controllers\API\RoleController;
use App\Http\Controllers\API\TokenController;
use App\Http\Controllers\API\UserController;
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
        // In-app notifications (STEP 08).
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
        Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id')->name('notifications.read');
    });

    // --- Signed in, active and email verified -------------------------------
    Route::middleware(['auth:sanctum', 'active', 'verified'])->group(function () {

        // Own addresses (STEP 06); AddressPolicy enforces ownership.
        Route::apiResource('addresses', AddressController::class);
        Route::patch('/addresses/{address}/default', [AddressController::class, 'setDefault'])->name('addresses.default');
        Route::get('/geocode/reverse', [LocationController::class, 'reverse'])->middleware('throttle:geocode')->name('geocode.reverse');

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

        // Planned modules: gated by role permissions now, answer 501 until built.
        // Residents create pickups, agents see assigned ones, admins manage all.
        Route::get('/pickup-requests', [PickupRequestController::class, 'index'])
            ->middleware('permission:pickups.create|pickups.view-assigned|pickups.manage')->name('pickup-requests.index');
        Route::get('/collection-agents', [CollectionAgentController::class, 'index'])
            ->middleware('permission:pickups.manage')->name('collection-agents.index');
        Route::get('/recycling-centers', [RecyclingCenterController::class, 'index'])
            ->middleware('permission:recycling-centers.manage|recycling-center.manage-own')->name('recycling-centers.index');
        Route::get('/recycling-records', [RecyclingRecordController::class, 'index'])
            ->middleware('permission:recycling-records.view|reports.view')->name('recycling-records.index');
        Route::get('/rewards', [RewardController::class, 'index'])
            ->middleware('permission:rewards.view-own|reports.view')->name('rewards.index');
        Route::get('/feedback', [FeedbackController::class, 'index'])
            ->middleware('permission:feedback.create|reports.view')->name('feedback.index');
    });
});
