<?php

namespace App\Models;

use App\Enums\ModerationActionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** STEP 20: one staff decision. Never changed or deleted; an appeal is a separate row. */
class ModerationAction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['action' => ModerationActionType::class, 'until' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Moderation actions cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Moderation actions cannot be deleted.'));
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by')->withTrashed();
    }

    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id')->withTrashed();
    }

    public function appeal(): HasOne
    {
        return $this->hasOne(ModerationAppeal::class);
    }
}
