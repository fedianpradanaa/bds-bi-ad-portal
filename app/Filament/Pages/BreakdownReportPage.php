<?php

namespace App\Filament\Pages;

use App\Services\Bds\BreakdownReportService;
use App\Services\Bds\BreakdownReportXlsxExporter;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class BreakdownReportPage extends Page
{
    protected string $view = 'filament.pages.breakdown-report-page';

    protected static ?string $slug = 'breakdown-reports';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationLabel = 'Breakdown Report';

    protected static ?string $title = 'Breakdown Report';

    protected static UnitEnum|string|null $navigationGroup = 'Reports & Operations';

    protected static ?int $navigationSort = 3;

    public ?string $startDate = null;
    public ?string $endDate = null;
    
    public ?string $tempStartDate = null;
    public ?string $tempEndDate = null;
    
    public string $reportLang = 'id';

    public bool $isFiltered = false;
    
    public static function canAccess(): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        return $user->isOperator()
            || $user->isSupervisor()
            || $user->isAdmin()
            || $user->isSuperAdmin()
            || $user->isTechnician();
    }

    public function mount(): void
    {
        $this->startDate = null;
        $this->endDate = null;
        $this->tempStartDate = Carbon::today()->format('Y-m-d');
        $this->tempEndDate = Carbon::today()->format('Y-m-d');
        $this->isFiltered = false;
    }

    public function applyFilter(): void
    {
        $this->startDate = $this->tempStartDate;
        $this->endDate = $this->tempEndDate;
        $this->isFiltered = true;

        Notification::make()
            ->title('Laporan Ditampilkan')
            ->body("Menampilkan data dari {$this->startDate} s.d. {$this->endDate}")
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportExcel')
                ->label('Export Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->action(function () {
                    $reports = ($this->isFiltered && $this->startDate && $this->endDate)
                        ? app(BreakdownReportService::class)->getReportsByDateRange($this->startDate, $this->endDate)
                        : collect();

                    return app(BreakdownReportXlsxExporter::class)->download(
                        $reports,
                        $this->reportLang,
                        $this->startDate,
                        $this->endDate,
                    );
                }),

            Action::make('printDirect')
                ->label('Print (A4)')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (): string => route('bds.breakdown-report.print', [
                    'start_date' => $this->startDate,
                    'end_date' => $this->endDate,
                    'lang'       => $this->reportLang,
                ]), shouldOpenInNewTab: true),
        ];
    }

    public function getReportServiceData(): array
    {
        $service = app(BreakdownReportService::class);
        
        // Hanya ambil data jika filter sudah dijalankan ($isFiltered true) atau tanggal sudah terisi
        $reports = ($this->isFiltered && $this->startDate && $this->endDate) 
            ? $service->getReportsByDateRange($this->startDate, $this->endDate) 
            : collect();

        $currentUser = Auth::user();
        $printer = $currentUser?->name ?? 'Administrator';

        return [
            'reports' => $reports,
            'startDate' => $this->startDate,
            'endDate' => $this->endDate,
            'reportLang' => $this->reportLang,
            'printer' => $printer,
            'printTimestamp' => Carbon::now()->format('d.m.Y H:i'),
        ];
    }
}