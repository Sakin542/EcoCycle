<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A document reminder that was sent. Unique per (document, recipient, stage). */
class VehicleDocumentReminder extends Model
{
    public $timestamps = false;

    protected $fillable = ['vehicle_document_id', 'user_id', 'stage', 'emailed', 'sent_at'];

    protected function casts(): array
    {
        return ['emailed' => 'boolean', 'sent_at' => 'datetime'];
    }
}
