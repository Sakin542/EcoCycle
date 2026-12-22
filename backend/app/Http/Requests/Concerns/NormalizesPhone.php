<?php

namespace App\Http\Requests\Concerns;

/**
 * Phone numbers are stored without spaces, dashes or brackets, so
 * "+880 1711-000000" and "+8801711000000" are the same number for the
 * unique check. Accepted: optional "+", then 7-15 digits (E.164 length).
 */
trait NormalizesPhone
{
    public const PHONE_REGEX = '/^\+?[0-9]{7,15}$/';

    protected function normalizePhone(): void
    {
        if (is_string($this->phone)) {
            $this->merge(['phone' => preg_replace('/[\s\-().]/', '', trim($this->phone))]);
        }
    }
}
