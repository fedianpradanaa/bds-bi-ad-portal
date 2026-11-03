<?php

use App\Http\Controllers\BdsCertificatePrintController;
use App\Http\Controllers\BreakdownReportExportController;
use App\Http\Controllers\BreakdownReportPrintController;
use App\Http\Controllers\BriquettingOperationLogController;
use App\Http\Controllers\ExternalApprovalController;
use App\Http\Controllers\OperationLogController;
use App\Http\Controllers\OutputReportPrintController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/admin');
});

Route::prefix('approval')->middleware(['throttle:60,1'])->group(function () {
    Route::get('/{token}', [ExternalApprovalController::class, 'show'])->name('approval.show');
    Route::post('/{token}/approve', [ExternalApprovalController::class, 'approve'])->name('approval.approve');
    Route::post('/{token}/reject', [ExternalApprovalController::class, 'reject'])->name('approval.reject');
});

Route::middleware(['auth'])->group(function () {
    Route::get('/operation-logs', [OperationLogController::class, 'index'])->name('operation-logs.index');
    Route::get('/operation-logs/export-pdf', [OperationLogController::class, 'exportPdf'])->name('operation-logs.export-pdf');
    Route::get('/operation-logs/export-excel', [OperationLogController::class, 'exportExcel'])->name('operation-logs.export-excel');
    Route::get('/briquetting-operation-logs', [BriquettingOperationLogController::class, 'index'])->name('briquetting-operation-logs.index');
    Route::get('/briquetting-operation-logs/export-pdf', [BriquettingOperationLogController::class, 'exportPdf'])->name('briquetting-operation-logs.export-pdf');
    Route::get('/briquetting-operation-logs/export-excel', [BriquettingOperationLogController::class, 'exportExcel'])->name('briquetting-operation-logs.export-excel');

    Route::get('/admin/bds-certificate-print', BdsCertificatePrintController::class)
        ->name('bds.certificate.print');
    Route::get('/admin/bds-output-report-print', OutputReportPrintController::class)
        ->name('bds.output-report.print');
});

Route::middleware(['auth'])->prefix('bds')->name('bds.')->group(function () {
    // Route Print Breakdown Report (A4)
    Route::get('/breakdown-report/print', BreakdownReportPrintController::class)->name('breakdown-report.print');

    // Route Export Excel Breakdown Report
    Route::get('/breakdown-report/export', BreakdownReportExportController::class)->name('breakdown-report.export');
});

Route::get('/login', function () {
    return redirect()->route('filament.admin.auth.login')
        ->with('warning', 'Sesi Anda telah habis. Silakan login kembali.');
})->name('login');
