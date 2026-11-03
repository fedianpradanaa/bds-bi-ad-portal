<?php

namespace App\Filament\Pages;

use App\Models\Bds\EventRecord3;
use App\Models\User;
use App\Services\Bds\BdsReportDataService;
use App\Services\Bds\BdsReportSyncService;
use App\Services\Bds\BreakdownReportService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class BdsReportPage extends Page
{
    protected string $view = 'filament.pages.bds-report-page';

    protected static ?string $slug = 'bds-reports';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?string $navigationLabel = 'Production Report';

    protected static ?string $title = 'Production Report';

    protected static UnitEnum|string|null $navigationGroup = 'Reports & Operations';

    protected static ?int $navigationSort = 1;

    public string $dateFilterMode = 'single';

    public ?string $selectedDate = null;

    public ?string $startDate = null;

    public ?string $endDate = null;

    public ?string $selectedBatch = null;

    public string $activeReport = 'report1';

    public string $activeTier = 'transfer';

    public ?int $selectedSupervisorId = null;

    public ?int $selectedTeamLeaderId = null;

    public static function canAccess(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        return $user->isOperator() || $user->isSupervisor() || $user->isAdmin() || $user->isSuperAdmin();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $latestRecord = EventRecord3::orderByDesc('timestamp')->first();
        if ($latestRecord && $latestRecord->timestamp) {
            $this->selectedDate = Carbon::parse($latestRecord->timestamp)->format('Y-m-d');
        } else {
            $this->selectedDate = date('Y-m-d');
        }

        $this->startDate = Carbon::parse($this->selectedDate)->subDays(7)->format('Y-m-d');
        $this->endDate = $this->selectedDate;

        $this->autoSelectSupervisor();
    }

    public function updatedSelectedDate(): void
    {
        $this->selectedBatch = null;
    }

    public function setReport(string $report): void
    {
        $this->activeReport = $report;
    }

    public function getBreakdownReportsProperty(): Collection
    {
        $service = app(BreakdownReportService::class);

        return $service->getReportsByDateRange($this->startDate, $this->endDate);
    }

    /**
     * Mengambil seluruh data kalkulasi dari Service berbasis Database Raw MySQL
     */
    protected function getReportServiceData(): array
    {
        $service = app(BdsReportDataService::class);

        return $service->getReportData(
            date: $this->selectedDate,
            batchId: $this->selectedBatch,
            supervisorId: $this->selectedSupervisorId,
            dateFilterMode: $this->dateFilterMode,
            startDate: $this->startDate,
            endDate: $this->endDate,
            teamLeaderId: $this->selectedTeamLeaderId
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncNow')
                ->label('Fetch Latest Data')
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->action(function (BdsReportSyncService $syncService): void {
                    $result = $syncService->sync($this->selectedDate, 'MANUAL_WEB');

                    if ($result['success']) {
                        Notification::make()->title('Sync Successful')->body($result['message'])->success()->send();
                    } else {
                        Notification::make()->title('Sync Failed')->body($result['message'])->danger()->send();
                    }
                }),

            Action::make('printCurrentSheet')
                ->label('Print Current Sheet (A4)')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->url(fn (): string => route('bds.certificate.print', [
                    'report' => $this->activeReport,
                    'date' => $this->selectedDate,
                    'batch' => $this->selectedBatch,
                    'supervisor_id' => $this->selectedSupervisorId,
                    'team_leader_id' => $this->selectedTeamLeaderId,
                ]), shouldOpenInNewTab: true),

            Action::make('printAllReports')
                ->label('Print All (1-8)')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->url(fn (): string => route('bds.certificate.print', [
                    'report' => 'all',
                    'date' => $this->selectedDate,
                    'batch' => $this->selectedBatch,
                    'supervisor_id' => $this->selectedSupervisorId,
                    'team_leader_id' => $this->selectedTeamLeaderId,
                ]), shouldOpenInNewTab: true),
        ];
    }

    public function getReport7GroupsProperty(): Collection
    {
        $data = $this->getReportServiceData();
        $rows = $data['report7'] ?? [];

        return collect($rows)->map(function ($row) {
            $get = static function ($data, string $key, $default = null) {
                if (is_array($data)) {
                    return $data[$key] ?? $default;
                }
                if (is_object($data)) {
                    return $data->{$key} ?? $default;
                }

                return $default;
            };

            $rawItems = $get($row, 'items', []);
            $rawItems = is_iterable($rawItems) ? $rawItems : [];

            $items = collect($rawItems)->map(function ($item) use ($get) {
                $weight = $get($item, 'beratTotal', 0);

                if (is_string($weight)) {
                    $weight = str_ireplace([' Kg', 'kg'], '', $weight);

                    // Konversi format Indonesia (titik = ribuan, koma = desimal) ke float standar PHP
                    if (str_contains($weight, '.') && str_contains($weight, ',')) {
                        $weight = str_replace('.', '', $weight); // Hapus titik ribuan
                        $weight = str_replace(',', '.', $weight); // Ubah koma desimal jadi titik
                    } elseif (str_contains($weight, ',')) {
                        $weight = str_replace(',', '.', $weight); // Ubah koma desimal jadi titik
                    }
                }

                return (object) [
                    'item_code' => $get($item, 'item', '-'),
                    'weight_kg' => (float) $weight,
                ];
            });

            // Jumlahkan total berat secara murni dari float item (hasilnya: 1242.98)
            $subtotalWeight = $items->sum('weight_kg');

            $idle = $get($row, 'idle_formatted',
                $get($row, 'idle', '00:00:00')
            );

            if (! is_string($idle) || trim($idle) === '' || $idle === '-') {
                $idle = '00:00:00';
            }

            return (object) [
                'no' => $get($row, 'no', 1),
                'batch_id' => $get($row, 'noBatch', ''),
                'start_time' => $get($row, 'mulai', ''),
                'end_time' => $get($row, 'selesai', ''),
                'idle_formatted' => $idle,
                'duration_formatted' => $get(
                    $row, 'duration_formatted',
                    $get($row, 'durasi', '00:00:00')
                ),
                'throughput_formatted' => $get(
                    $row, 'throughput_formatted',
                    $get($row, 'throughput', '0.00 Kg/J')
                ),
                'mode' => $get($row, 'mode', ''),
                'operator' => $get(
                    collect($rawItems)->first(),
                    'operator',
                    'CCS_BDS'
                ),
                'items' => $items,
                'subtotal_weight' => $subtotalWeight,
            ];
        });
    }

    public function getAvailableDatesProperty(): Collection
    {
        return EventRecord3::selectRaw('DATE(timestamp) as dt')
            ->distinct()
            ->orderByDesc('dt')
            ->pluck('dt')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'));
    }

    // Properti pendukung agar langsung terhubung dengan data Service
    public function getBatchesProperty(): Collection
    {
        return $this->getReportServiceData()['batches'] ?? collect();
    }

    public function getBatchItemGroupsProperty(): Collection
    {
        return $this->getReportServiceData()['batchItemGroups'] ?? collect();
    }

    public function getTransferPalletRecordsProperty(): Collection
    {
        return $this->getReportServiceData()['transferPalletRecords'] ?? collect();
    }

    public function getRoboticArmPalletRecordsProperty(): Collection
    {
        return collect($this->getReportServiceData()['report4']['rows'] ?? [])->map(fn ($row) => (object) $row);
    }

    public function getDepalletizerTrayRecordsProperty(): Collection
    {
        return $this->getReportServiceData()['depalletizerTrayRecords'] ?? collect();
    }

    public function getFeederTrayRecordsProperty(): Collection
    {
        $data = $this->getReportServiceData();

        $rows = $data['report6']['rows'] ?? [];

        return collect($rows)->map(fn (array $row) => (object) [
            'batch_id' => $row['noBatch'] ?? '',
            'pallet_id' => $row['palletId'] ?? '',
            'feeder_start_time' => $row['mulai'] ?? null,
            'feeder_end_time' => $row['selesai'] ?? null,
            'transport_id' => $row['transportId'] ?? '',
            'tray_id' => $row['trayId'] ?? '',
            'item_code' => $row['item'] ?? '',
            'transport_mode' => $row['mode'] ?? '',
            'trayKantong' => $row['trayKantong'] ?? '0 Kg',
            'sejumlah' => $row['sejumlah'] ?? '',
            'durasi' => $row['durasi'] ?? '00:00:00',
            'throughput' => $row['throughput'] ?? '0.00 Kantong/J',
        ]);
    }

    public function getFeederTrayJumlahProperty(): array
    {
        return $this->getReportServiceData()['report6']['jumlah'] ?? [];
    }

    public function getReport7Property(): Collection
    {
        return collect($this->getReportServiceData()['report7'] ?? [])
            ->map(fn ($row) => (array) $row);
    }

    public function getCertificateDenominationsProperty(): Collection
    {
        return $this->getReportServiceData()['certificateDenominations'] ?? collect();
    }

    public function getFormattedDateDotProperty(): string
    {
        return $this->getReportServiceData()['formattedDateDot'] ?? date('d.m.Y');
    }

    public function getFormattedDateSlashProperty(): string
    {
        return $this->getReportServiceData()['formattedDateSlash'] ?? date('d/m/Y');
    }

    public function getSupervisorsProperty(): Collection
    {
        return User::where('role', 'supervisor')->orderBy('name')->get();
    }

    public function getTeamLeadersProperty(): Collection
    {
        return User::where('is_team_leader', true)->orWhere('role', 'operator')->orderBy('name')->get();
    }

    public function autoSelectSupervisor(): void
    {
        $defaultSup = User::where('role', 'supervisor')->first();
        $this->selectedSupervisorId = $defaultSup?->id;

        $defaultTl = User::where('is_team_leader', true)->first() ?? User::where('role', 'operator')->first();
        $this->selectedTeamLeaderId = $defaultTl?->id;
    }
}
