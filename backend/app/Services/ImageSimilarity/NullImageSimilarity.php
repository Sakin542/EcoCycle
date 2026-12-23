<?php

namespace App\Services\ImageSimilarity;

use App\Contracts\ImageSimilarity;
use App\Models\WasteReport;

/** No image comparison: the default until a real implementation is bound. */
class NullImageSimilarity implements ImageSimilarity
{
    public function compare(WasteReport $a, WasteReport $b): ?float
    {
        return null;
    }
}
