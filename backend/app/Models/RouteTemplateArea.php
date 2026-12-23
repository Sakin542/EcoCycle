<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A district (optionally one upazila and/or area) that a route template covers. */
class RouteTemplateArea extends Model
{
    protected $fillable = ['district', 'upazila', 'area'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(RouteTemplate::class, 'route_template_id');
    }
}
