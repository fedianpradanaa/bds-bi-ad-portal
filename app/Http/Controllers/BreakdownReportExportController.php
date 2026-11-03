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
    ): BinaryFileResponse
    {
        $request->validate([
            'lang' => ['sometimes', 'in:id,en'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $lang = $request->query('lang', 'id');
        $reports = $service->getReportsByDateRange($startDate, $endDate);

        return $exporter->download($reports, $lang, $startDate, $endDate);
    }
}