<?php

use App\Http\Controllers\API\AddressController;
use App\Http\Controllers\API\AuthController;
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
        Route::get('/waste-categories', [WasteCategoryController::class, 'index'])->name('waste-categories.index');
        Route::get('/waste-categories/{waste_category}', [WasteCategoryController::class, 'show'])->name('waste-categories.show');
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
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

        Route::middleware('permission:waste-categories.manage')->group(function () {
            Route::post('/waste-categories', [WasteCategoryController::class, 'store'])->name('waste-categories.store');
            Route::patch('/waste-categories/{waste_category}', [WasteCategoryController::class, 'update'])->name('waste-categories.update');
            Route::delete('/waste-categories/{waste_category}', [WasteCategoryController::class, 'destroy'])->name('waste-categories.destroy');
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
