<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OperationLogPdfExporter;
use App\Services\OperationLogQueryService;
use App\Services\OperationLogXlsxExporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class OperationLogController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        $this->denyTechnicianAccess();

        return redirect()->route('filament.admin.pages.operation-logs', $request->query());
    }

    public function exportPdf(
        Request $request,
        OperationLogQueryService $queryService,
        OperationLogPdfExporter $pdfExporter
    ): Response {
        $this->denyTechnicianAccess();

        $filters = $queryService->validatedFilters($request);

        abort_unless(
            $queryService->hasFilters($filters),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Apply at least one filter before exporting operation logs.'
        );

        $query = $queryService->query($filters)
            ->orderByDesc('timestamp')
            ->orderByDesc('id');
        $totalLogs = (clone $query)->count();
        $printedAt = now('Asia/Jakarta')->format('d.m.Y H:i:s');
        $filename = 'bds-operation-logs-'.now('Asia/Jakarta')->format('Ymd-His').'.pdf';
        $pdf = $pdfExporter->render(
            $query->cursor(),
            $totalLogs,
            $filters,
            Auth::user()->name,
            $printedAt
        );

        return response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportExcel(
        Request $request,
        OperationLogQueryService $queryService,
        OperationLogXlsxExporter $xlsxExporter
    ): BinaryFileResponse {
        $this->denyTechnicianAccess();

        $filters = $queryService->validatedFilters($request);

        abort_unless(
            $queryService->hasFilters($filters),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Apply at least one filter before exporting operation logs.'
        );

        $query = $queryService->query($filters)
            ->orderByDesc('timestamp')
            ->orderByDesc('id');

        return $xlsxExporter->download($query->cursor(), $filters);
    }

    private function denyTechnicianAccess(): void
    {
        $user = Auth::user();

        abort_if($user instanceof User && $user->isTechnician(), Response::HTTP_FORBIDDEN);
    }
}
