<?php

namespace App\Http\Controllers;

use App\Services\Bds\BreakdownReportService;
use App\Services\Bds\BreakdownReportXlsxExporter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BreakdownReportExportController extends Controller
{
    public function __invoke(
        Request $request,
        BreakdownReportService $service,
        BreakdownReportXlsxExporter $exporter,
    ): BinaryFileResponse {
        $request->validate([
            'lang' => ['sometimes', 'in:id,en'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $request->validate([
                'end_date' => ['after_or_equal:start_date'],
            ]);
        }

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $lang = $request->query('lang', 'id');
        $reports = $service->filterReports(
            $service->getReportsByDateRange($startDate, $endDate),
            $request->query('search')
        );

        return $exporter->download($reports, $lang, $startDate, $endDate);
    }
}
