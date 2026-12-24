<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One opening period (STEP 17): ISO weekday, opens and closes (closes earlier = after midnight). */
class RecyclingCenterHour extends Model
{
    protected $fillable = ['weekday', 'opens_at', 'closes_at'];

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }
}
