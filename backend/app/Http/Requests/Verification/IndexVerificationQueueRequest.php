<?php

namespace App\Http\Requests\Verification;

use App\Enums\ReportVerificationStatus;
use App\Http\Requests\WasteReport\IndexManagedWasteReportsRequest;
use Illuminate\Validation\Rule;

/**
 * GET /admin/waste-reports/pending: the verification queue. Open reports by default;
 * `scope=all` (or a verification_status) widens it. Adds district/area search.
 */
class IndexVerificationQueueRequest extends IndexManagedWasteReportsRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'verification_status' => ['nullable', Rule::enum(ReportVerificationStatus::class)],
            'district' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', Rule::in(['open', 'all'])],
        ];
    }
}
