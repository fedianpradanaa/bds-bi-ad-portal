<?php

namespace App\Filament\Pages;

use App\Services\BriquettingOperationLogQueryService;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class BriquettingOperationLogPage extends Page
{
    protected string $view = 'filament.pages.briquetting-operation-log-page';

    protected static ?string $slug = 'briquetting-operation-logs';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Briquetting Operation Log';

    protected static ?string $title = 'Briquetting Operation Log';

    protected static UnitEnum|string|null $navigationGroup = 'Reports & Operations';

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && ! $user->isTechnician();
    }

    /**
     * @return array{
     *     logs: LengthAwarePaginator|null,
     *     filters: array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null},
     *     logLevels: array<string>,
     *     isFiltered: bool
     * }
     */
    protected function getViewData(): array
    {
        $queryService = app(BriquettingOperationLogQueryService::class);
        $filters = $queryService->validatedFilters(request());

        $isFiltered = $queryService->hasFilters($filters);

        if (! $isFiltered) {
            return [
                'logs' => null,
                'filters' => $filters,
                'logLevels' => ['DEBUG', 'INFO', 'WARN', 'ERROR', 'FATAL'],
                'isFiltered' => false,
            ];
        }

        $logs = $queryService->query($filters)
            ->orderByDesc('timestamp')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return [
            'logs' => $logs,
            'filters' => $filters,
            'logLevels' => ['DEBUG', 'INFO', 'WARN', 'ERROR', 'FATAL'],
            'isFiltered' => true,
        ];
    }
}
