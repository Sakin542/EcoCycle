<?php

namespace App\Models;

use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/** STEP 20: a word or phrase for the automatic text check (English, Bangla or Banglish). */
class ModerationWord extends Model
{
    use RecordsAudit;

    protected $fillable = ['term', 'language', 'category', 'points', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'needs_review' => 'boolean', 'points' => 'integer'];
    }

    protected static function booted(): void
    {
        $forget = fn (ModerationWord $w) => Cache::forget("moderation-words:{$w->category}");
        static::saved($forget);
        static::deleted($forget);
    }
}
