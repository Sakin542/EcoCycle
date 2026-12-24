<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\BinType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/bin-inspection-schedules (STEP 15): one schedule for the chosen bins, or for every
 * bin in an area and / or of a type. PATCH …/{schedule}: change one schedule.
 */
class InspectionScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $patch = $this->isMethod('patch');
        $s = $patch ? ['sometimes'] : [];
        $max = (int) config('ecocycle.bin_monitoring.inspection.max_every_days');

        return [
            'smart_bin_ids' => ['nullable', 'array', 'max:'.(int) config('ecocycle.bin_monitoring.inspection.bulk_limit')],
            'smart_bin_ids.*' => ['integer', Rule::exists('smart_bins', 'id')->whereNull('deleted_at')],
            'area' => ['nullable', 'string', 'max:100'],
            'bin_type' => ['nullable', Rule::enum(BinType::class)],
            'every_days' => [...$s, 'required', 'integer', 'min:1', "max:{$max}"],
            'next_due_on' => [...$s, 'required', 'date'],
            'collector_id' => ['nullable', 'integer', Rule::exists('collectors', 'id')->whereNull('deleted_at')],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
