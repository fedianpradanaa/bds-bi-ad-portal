<?php

namespace App\Http\Controllers;

use App\Models\BriquettingOperationLog;
use App\Models\User;
use App\Services\BriquettingOperationLogQueryService;
use App\Services\OperationLogPdfExporter;
use App\Services\OperationLogXlsxExporter;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class BriquettingOperationLogController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        $this->denyTechnicianAccess();

        return redirect()->route('filament.admin.pages.briquetting-operation-logs', $request->query());
    }

    public function exportPdf(
        Request $request,
        BriquettingOperationLogQueryService $queryService,
        OperationLogPdfExporter $pdfExporter
    ): Response {
        $this->denyTechnicianAccess();

        $filters = $queryService->validatedFilters($request);

        abort_unless(
            $queryService->hasFilters($filters),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Apply at least one filter before exporting Briquetting operation logs.'
        );

        $query = $queryService->query($filters)
            ->orderByDesc('timestamp')
            ->orderByDesc('id');
        $totalLogs = (clone $query)->count();
        $printedAt = now('Asia/Jakarta')->format('d.m.Y H:i:s');
        $filename = 'briquetting-operation-logs-'.now('Asia/Jakarta')->format('Ymd-His').'.pdf';
        $pdf = $pdfExporter->render(
            $this->logsWithMappingDetails($query, false),
            $totalLogs,
            $filters,
            Auth::user()->name,
            $printedAt,
            'BRIQUETTING OPERATION LOG',
            [
                'mapping_value' => 'Code',
                'mapping_description' => 'Mapped description',
                'recommended_action' => 'Recommended action',
            ]
        );

        return response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportExcel(
        Request $request,
        BriquettingOperationLogQueryService $queryService,
        OperationLogXlsxExporter $xlsxExporter
    ): BinaryFileResponse {
        $this->denyTechnicianAccess();

        $filters = $queryService->validatedFilters($request);

        abort_unless(
            $queryService->hasFilters($filters),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Apply at least one filter before exporting Briquetting operation logs.'
        );

        $query = $queryService->query($filters)
            ->orderByDesc('timestamp')
            ->orderByDesc('id');

        return $xlsxExporter->download(
            $this->logsWithMappingDetails($query, false),
            $filters,
            'BRIQUETTING OPERATION LOG',
            'Briquetting-Operation-Log',
            'Briquetting Operation Log',
            [
                'mapping_value' => 'Code',
                'mapping_description' => 'Mapped description',
                'recommended_action' => 'Recommended action',
            ]
        );
    }

    private function denyTechnicianAccess(): void
    {
        $user = Auth::user();

        abort_if($user instanceof User && $user->isTechnician(), Response::HTTP_FORBIDDEN);
    }

    /**
     * @param  Builder<BriquettingOperationLog>  $query
     * @return Generator<int, BriquettingOperationLog>
     */
    private function logsWithMappingDetails(Builder $query, bool $appendMappingToMessage): Generator
    {
        foreach ($query->lazy(500) as $log) {
            $master = $log->master;
            $mappingDescription = $master->code.' '.$master->category.': '.$master->description;
            $log->setAttribute('mapping_value', $master->mapping_value);
            $log->setAttribute('mapping_code', $master->code);
            $log->setAttribute('mapping_category', $master->category);
            $log->setAttribute('mapping_description', $master->description);
            $log->setAttribute('recommended_action', $master->recommended_action);

            if ($appendMappingToMessage) {
                $recommendedAction = $master->recommended_action === null
                    ? ''
                    : "\nRecommended action: ".$master->recommended_action;

                $log->message_detail = "Mapping value: {$master->mapping_value}\n"
                    ."Mapping: {$mappingDescription}{$recommendedAction}\n\n"
                    ."Original log:\n{$log->message_detail}";
            }

            yield $log;
        }
    }
}
