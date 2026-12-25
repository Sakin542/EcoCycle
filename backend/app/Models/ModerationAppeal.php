<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** STEP 20: the owner's one appeal against a moderation action, decided by another staff member when possible. */
class ModerationAppeal extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'decided_by_same_staff' => 'boolean'];
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(ModerationAction::class, 'moderation_action_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
