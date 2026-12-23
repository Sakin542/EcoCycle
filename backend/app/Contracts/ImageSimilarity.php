<?php

namespace App\Contracts;

use App\Models\WasteReport;

/**
 * Compares the photos of two waste reports (STEP 09 extension point).
 *
 * The default binding (NullImageSimilarity) returns null: no image comparison yet.
 * A later version can bind an implementation based on perceptual hashes (pHash/dHash),
 * image embeddings or a computer-vision service such as the existing vision container.
 *
 * The score only adjusts a suggestion that location or text already raised:
 * DuplicateDetectionService never suggests, let alone decides, a duplicate from
 * similar photos alone.
 */
interface ImageSimilarity
{
    /** 0 (unrelated) … 1 (same scene), or null when it can't be judged. */
    public function compare(WasteReport $a, WasteReport $b): ?float;
}
