<?php

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\CollectionAgentController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\FeedbackController;
use App\Http\Controllers\API\HealthController;
use App\Http\Controllers\API\NotificationController;
use App\Http\Controllers\API\PickupRequestController;
use App\Http\Controllers\API\RecyclingCenterController;
use App\Http\Controllers\API\RecyclingRecordController;
use App\Http\Controllers\API\RewardController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\WasteCategoryController;
use Illuminate\Support\Facades\Route;

/*
| EcoCycle REST API, version 1. Base URL: {APP_URL}/api/v1
| Every route is rate limited. "auth:sanctum" requires a Bearer token;
| "active" rejects suspended accounts; "permission:x" checks an ability.
*/

Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {

    Route::get('/health', [HealthController::class, 'index'])->name('health');

    // --- Authentication ------------------------------------------------------
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('/register', [AuthController::class, 'register'])->name('register');
            Route::post('/login', [AuthController::class, 'login'])->name('login');
        });

        Route::middleware('auth:sanctum')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
            Route::get('/user', [AuthController::class, 'user'])->middleware('active')->name('user');
            Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('active')->name('refresh');
        });
    });

    // --- Authenticated, active users ----------------------------------------
    Route::middleware(['auth:sanctum', 'active'])->group(function () {

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        // Users (administration)
        Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view')->name('users.index');
        Route::get('/users/{user}', [UserController::class, 'show'])->middleware('permission:users.view')->name('users.show');
        Route::patch('/users/{user}', [UserController::class, 'update'])->middleware('permission:users.manage')->name('users.update');
        Route::put('/users/{user}/roles', [UserController::class, 'assignRoles'])->middleware('permission:roles.assign')->name('users.roles');

        // Waste categories: everyone can read active ones; managers can write.
        Route::get('/waste-categories', [WasteCategoryController::class, 'index'])->name('waste-categories.index');
        Route::get('/waste-categories/{waste_category}', [WasteCategoryController::class, 'show'])->name('waste-categories.show');
        Route::middleware('permission:waste-categories.manage')->group(function () {
            Route::post('/waste-categories', [WasteCategoryController::class, 'store'])->name('waste-categories.store');
            Route::patch('/waste-categories/{waste_category}', [WasteCategoryController::class, 'update'])->name('waste-categories.update');
            Route::delete('/waste-categories/{waste_category}', [WasteCategoryController::class, 'destroy'])->name('waste-categories.destroy');
        });

        // Planned modules: registered now, answer 501 until built.
        Route::get('/pickup-requests', [PickupRequestController::class, 'index'])->name('pickup-requests.index');
        Route::get('/collection-agents', [CollectionAgentController::class, 'index'])->name('collection-agents.index');
        Route::get('/recycling-centers', [RecyclingCenterController::class, 'index'])->name('recycling-centers.index');
        Route::get('/recycling-records', [RecyclingRecordController::class, 'index'])->name('recycling-records.index');
        Route::get('/rewards', [RewardController::class, 'index'])->name('rewards.index');
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('/feedback', [FeedbackController::class, 'index'])->name('feedback.index');
    });
});
