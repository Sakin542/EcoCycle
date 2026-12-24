<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One message sent about bin alerts (STEP 16). UNIQUE (user, dedupe key, channel): sent once. */
class SmartBinAlertDelivery extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];
}
