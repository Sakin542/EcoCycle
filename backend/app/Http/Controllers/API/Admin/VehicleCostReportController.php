<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\CostReportRequest;
use App\Http\Responses\ApiResponse;
use App\Services\VehicleCostReportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Cost per km report and its CSV (STEP 12); routes require vehicles.reports. */
class VehicleCostReportController extends Controller
{
    public function __construct(private readonly VehicleCostReportService $reports) {}

    public function show(CostReportRequest $request): JsonResponse
    {
        return ApiResponse::success($this->reports->report($request->validated()), 'Cost report retrieved successfully');
    }

    /** The same report as CSV; cells that look like formulas are made safe. */
    public function csv(CostReportRequest $request): StreamedResponse
    {
        $report = $this->reports->report($request->validated());
        $rows = $this->reports->csvRows($report);
        $name = "vehicle-cost-report-{$report['period']['from']}-to-{$report['period']['to']}.csv";

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so spreadsheet apps read the text correctly
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
