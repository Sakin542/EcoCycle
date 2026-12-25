<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** STEP 20: one user blocks another (no chats, offers or requests between them). */
class UserBlock extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['blocker_id', 'blocked_id'];
}
