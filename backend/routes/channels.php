<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
| WebSocket channels (Laravel Reverb). The React app signs in to a private channel
| through POST /api/v1/broadcasting/auth with its Sanctum token.
*/

// Each user's notifications: only that user, while the account is active.
Broadcast::channel('users.{id}', fn (User $user, int $id) => $user->id === $id && $user->isActive());
