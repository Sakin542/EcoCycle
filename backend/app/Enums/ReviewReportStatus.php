<?php

namespace App\Enums;

/** A manager's report about a review (STEP 17). */
enum ReviewReportStatus: string
{
    case Open = 'open';
    case Dismissed = 'dismissed';
    case Actioned = 'actioned';
}
