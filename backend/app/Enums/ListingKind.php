<?php

namespace App\Enums;

/** STEP 20: sell = material for sale; buy = a verified buyer's request. */
enum ListingKind: string
{
    case Sell = 'sell';
    case Buy = 'buy';

    public function label(): string
    {
        return $this === self::Sell ? 'For sale' : 'Buyer request';
    }
}
