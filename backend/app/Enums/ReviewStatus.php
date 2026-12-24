<?php

namespace App\Enums;

/** A recycling center review (STEP 17): published, or hidden by an admin (with a reason). */
enum ReviewStatus: string
{
    case Published = 'published';
    case Hidden = 'hidden';
}
