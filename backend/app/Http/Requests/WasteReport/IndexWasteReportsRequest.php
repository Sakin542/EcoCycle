<?php

namespace App\Http\Requests\WasteReport;

use App\Enums\WasteReportPriority;
use App\Enums\WasteReportStatus;
use App\Enums\WasteReportType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /waste-reports (own reports). */
class IndexWasteReportsRequest extends FormRequest
{
    public const SORTABLE = ['reported_at', 'updated_at', 'priority', 'title'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $sorts = collect(self::SORTABLE)->flatMap(fn ($c) => [$c, "-{$c}"])->all();

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(WasteReportStatus::class)],
            'report_type' => ['nullable', Rule::enum(WasteReportType::class)],
            'priority' => ['nullable', Rule::enum(WasteReportPriority::class)],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'open' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in($sorts)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('ecocycle.pagination.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
