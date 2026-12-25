<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** STEP 20: the automatic text check's answer for one text (staff see the rules; users never do). */
class TextCheckResult extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['rules' => 'array', 'points' => 'integer'];
    }
}
