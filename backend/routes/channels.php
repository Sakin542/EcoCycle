<?php

use App\Enums\PermissionSlug;
use App\Models\User;
use App\Services\LiveRecords;
use Illuminate\Support\Facades\Broadcast;

/*
| WebSocket channels (Laravel Reverb). The React app signs in to a private channel
| through POST /api/v1/broadcasting/auth with its Sanctum token.
*/

// Each user's notifications: only that user, while the account is active.
Broadcast::channel('users.{id}', fn (User $user, int $id) => $user->id === $id && $user->isActive());

// Live vehicle updates for staff (STEP 12): needs vehicles.view. Collectors hear about their own
// vehicle on users.{id}; the payload carries no costs.
Broadcast::channel('vehicles', fn (User $user) => $user->isActive() && $user->hasPermission(PermissionSlug::VehiclesView));

// Live smart bins (STEP 14): staff and collectors. The payload is a small snapshot (level,
// status, condition, last reading); no serial numbers, notes or costs.
// Live collection routes for staff (STEP 13): needs routes.manage. Collectors hear their own route
// on users.{id}; residents get only "refresh your tracking" there, never a position.
Broadcast::channel('collection-routes', fn (User $user) => $user->isActive() && $user->hasPermission(PermissionSlug::RoutesManage));

// Live pages (pickups, waste reports, cleanups, collectors): staff with the page's permission.
// The payload is only { topic, id }; pages fetch the record again through the API.
foreach (LiveRecords::TOPICS as $topic => $permissions) {
    Broadcast::channel("live.{$topic}", fn (User $user) => $user->isActive() && collect($permissions)->contains(fn ($p) => $user->hasPermission($p)));
}

Broadcast::channel('smart-bins', fn (User $user) => $user->isActive()
    && ($user->hasPermission(PermissionSlug::SmartBinsManage) || $user->hasPermission(PermissionSlug::SmartBinsUpdateLevel)));
