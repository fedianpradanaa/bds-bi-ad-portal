<?php

namespace App\Services;

use App\Models\BriquettingOperationLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class BriquettingOperationLogQueryService
{
    /**
     * @return array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}
     */
    public function validatedFilters(Request $request): array
    {
        $endDateRules = ['nullable', 'date_format:Y-m-d'];
        if ($request->filled('start_date')) {
            $endDateRules[] = 'after_or_equal:start_date';
        }

        return $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => $endDateRules,
            'level' => ['nullable', 'in:DEBUG,INFO,WARN,ERROR,FATAL'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /**
     * @param  array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}  $filters
     */
    public function hasFilters(array $filters): bool
    {
        return filled($filters['start_date'] ?? null)
            || filled($filters['end_date'] ?? null)
            || filled($filters['level'] ?? null)
            || filled($filters['q'] ?? null);
    }

    /**
     * @param  array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}  $filters
     * @return Builder<BriquettingOperationLog>
     */
    public function query(array $filters): Builder
    {
        return BriquettingOperationLog::query()
            ->whereHas('master')
            ->with('master')
            ->when($filters['start_date'] ?? null, function (Builder $query, string $startDate): void {
                $query->where('timestamp', '>=', Carbon::createFromFormat('Y-m-d', $startDate)->startOfDay());
            })
            ->when($filters['end_date'] ?? null, function (Builder $query, string $endDate): void {
                $query->where('timestamp', '<', Carbon::createFromFormat('Y-m-d', $endDate)->addDay()->startOfDay());
            })
            ->when($filters['level'] ?? null, function (Builder $query, string $level): void {
                $query->where('log_level', $level);
            })
            ->when(isset($filters['q']) && $filters['q'] !== '', function (Builder $query) use ($filters): void {
                $search = $filters['q'];
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('message_detail', 'like', '%'.$search.'%')
                        ->orWhere('component_modul', 'like', '%'.$search.'%');
                    $query->orWhereHas('master', function (Builder $masterQuery) use ($search): void {
                        $masterQuery->where('mapping_value', 'like', '%'.$search.'%')
                            ->orWhere('code', 'like', '%'.$search.'%')
                            ->orWhere('description', 'like', '%'.$search.'%')
                            ->orWhere('recommended_action', 'like', '%'.$search.'%');
                    });
                });
            });
    }
}
