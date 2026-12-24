<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A date with different hours, or closed (STEP 17). Wins over the weekly hours on that date. */
class RecyclingCenterSpecialHour extends Model
{
    protected $fillable = ['date', 'is_closed', 'opens_at', 'closes_at', 'reason'];

    protected function casts(): array
    {
        return ['date' => 'date', 'is_closed' => 'boolean'];
    }
}
