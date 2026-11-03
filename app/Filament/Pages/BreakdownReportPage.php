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

    public string $tempSearch = '';

    public string $search = '';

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
        $this->tempSearch = '';
        $this->search = '';
        $this->isFiltered = false;
    }

    public function applyFilter(): void
    {
        $this->validate([
            'tempStartDate' => ['required', 'date_format:Y-m-d'],
            'tempEndDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:tempStartDate'],
            'tempSearch' => ['nullable', 'string', 'max:255'],
        ]);

        $this->startDate = $this->tempStartDate;
        $this->endDate = $this->tempEndDate;
        $this->search = trim($this->tempSearch);
        $this->isFiltered = true;

        Notification::make()
            ->title('Laporan Ditampilkan')
            ->body("Menampilkan data dari {$this->startDate} s.d. {$this->endDate}")
            ->success()
            ->send();
    }

    public function resetFilters(): void
    {
        $this->startDate = null;
        $this->endDate = null;
        $this->tempStartDate = Carbon::today()->format('Y-m-d');
        $this->tempEndDate = Carbon::today()->format('Y-m-d');
        $this->tempSearch = '';
        $this->search = '';
        $this->isFiltered = false;
        $this->resetValidation();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportExcel')
                ->label('Export Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->action(function () {
                    $service = app(BreakdownReportService::class);
                    $reports = ($this->isFiltered && $this->startDate && $this->endDate)
                        ? $service->filterReports(
                            $service->getReportsByDateRange($this->startDate, $this->endDate),
                            $this->search
                        )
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
                    'lang' => $this->reportLang,
                    'search' => $this->search,
                ]), shouldOpenInNewTab: true),
        ];
    }

    public function getReportServiceData(): array
    {
        $service = app(BreakdownReportService::class);

        // Query report data only after the date range has been applied.
        $reports = ($this->isFiltered && $this->startDate && $this->endDate)
            ? $service->filterReports(
                $service->getReportsByDateRange($this->startDate, $this->endDate),
                $this->search
            )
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
