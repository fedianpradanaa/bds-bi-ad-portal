<?php

namespace App\Services\Bds;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BreakdownReportService
{
    public function filterReports(Collection $reports, ?string $search): Collection
    {
        $search = mb_strtolower(trim($search ?? ''));
        if ($search === '') {
            return $reports;
        }

        $searchableFields = [
            'date',
            'event_start',
            'event_unit',
            'event_number',
            'event_stop',
            'duration',
            'eng_description',
            'ind_description',
            'applicable_unit',
            'unit_name',
            'assembly_group',
        ];

        return $reports
            ->filter(function (object $report) use ($search, $searchableFields): bool {
                foreach ($searchableFields as $field) {
                    $value = mb_strtolower((string) ($report->{$field} ?? ''));

                    if (mb_strpos($value, $search) !== false) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    public function getReportsByDataRange(?string $startDate, ?string $endDate): Collection
    {
        $query = DB::table('breakdown_reports as b')
            ->leftJoin('breakdown_unit_mappings as m', function ($join) {
                $join->on(DB::raw("COALESCE(b.event_number, '0000')"), '=', 'm.event_number');
            })
            ->leftJoin(DB::raw('(SELECT 1 AS unit_id UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) as u'), function ($join) {
                $join->on(function ($q) {
                    $q->where('m.mapping_code', '=', 0)
                        ->whereBetween('u.unit_id', [1, 3]);
                })->orOn('m.mapping_code', '=', 'u.unit_id');
            })
            ->select(
                'b.*',
                'u.unit_id as applicable_unit',
                'm.assembly_group',
                DB::raw("CASE u.unit_id
                    WHEN 1 THEN 'Transfer Unit (Unit 1)'
                    WHEN 2 THEN 'Palletization & De-palletization (Unit 2)'
                    WHEN 3 THEN 'Feeder Unit (Unit 3)'
                    WHEN 4 THEN 'Shredder Unit (Unit 4)'
                    WHEN 5 THEN 'Briquetting System (Unit 5)'
                    ELSE 'General System'
                END as unit_name")
            );

        if ($startDate && $endDate) {
            $query->whereBetween('b.date', [$startDate, $endDate]);
        }

        // Urutkan berdasarkan waktu event_start, lalu urutkan berdasarkan unit (1 ke 5)
        return $query->orderBy('b.event_start', 'asc')
            ->orderBy('u.unit_id', 'asc')
            ->get();
    }

    public function getReportsByDateRange(?string $startDate, ?string $endDate): Collection
    {
        return $this->getReportsByDataRange($startDate, $endDate);
    }

    public function parseDescription(string $description, string $lang = 'en'): array
    {
        $details = '-';
        $followUp = '-';

        if (empty($description)) {
            return compact('details', 'followUp');
        }

        if (stripos($description, 'Triggered by') !== false || stripos($description, 'Dipicu oleh') !== false) {
            $parts = preg_split('/(Remedy|Solusi):/i', $description);
            $details = trim(str_replace(['Triggered by:', 'Dipicu oleh:'], '', $parts[0] ?? ''));
            $followUp = trim($parts[1] ?? '-');
        } elseif (stripos($description, '->') !== false) {
            $parts = explode('->', $description);
            $details = trim($parts[0]);
            $followUp = trim($parts[1] ?? '-');
        } else {
            $details = trim($description);
        }

        $details = strip_tags(html_entity_decode($details));
        $followUp = strip_tags(html_entity_decode($followUp));

        return [
            'details' => $details,
            'follow_up' => $followUp,
        ];
    }
}
