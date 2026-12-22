<?php

namespace App\Enums;

/** How a waste category is measured at pickup. */
enum WasteUnit: string
{
    case Kilogram = 'kg';
    case Item = 'item';
    case Liter = 'liter';
}
