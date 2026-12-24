<?php

namespace App\Enums;

/** Who opened a bin problem report (STEP 15): staff or a collector, or residents. */
enum BinProblemSource: string
{
    case Staff = 'staff';
    case Resident = 'resident';
}
