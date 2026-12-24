<?php

namespace App\Models;

use App\Enums\BinAlertType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staff member's choice per alert type (STEP 16): in-app and email. Missing = config default. */
class SmartBinAlertPreference extends Model
{
    protected $fillable = ['alert_type', 'in_app', 'email'];

    protected function casts(): array
    {
        return ['alert_type' => BinAlertType::class, 'in_app' => 'boolean', 'email' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
