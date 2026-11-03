<?php

namespace App\Http\Controllers;

use App\Services\Bds\BdsReportDataService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class BdsCertificatePrintController extends Controller
{
    public function __invoke(Request $request, BdsReportDataService $reportDataService): View
    {
        abort_if(Auth::user()?->isTechnician(), 403);

        $date = $request->query('date', date('Y-m-d'));
        $batchId = $request->query('batch');
        $supervisorId = $request->query('supervisor_id') ? (int) $request->query('supervisor_id') : null;
        $teamLeaderId = $request->query('team_leader_id') ? (int) $request->query('team_leader_id') : null;

        // Default aktif ke report1 jika tidak dipilih
        $activeReport = $request->query('report', 'report1');
        $dateFilterMode = $request->query('date_filter_mode', 'single');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        // Mengambil data terstruktur 8 report dari service database
        $data = $reportDataService->getReportData($date, $batchId, $supervisorId, $dateFilterMode, $startDate, $endDate, $teamLeaderId);

        // --- TAMBAHAN KODE UNTUK MENGOLAH REPORT 7 GROUPS ---
        $rows = $data['report7'] ?? [];
        dd($rows[0]['items'] ?? []);
        $report7Groups = collect($rows)->map(function ($row) {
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

                    if (str_contains($weight, '.') && str_contains($weight, ',')) {
                        $weight = str_replace('.', '', $weight);
                        $weight = str_replace(',', '.', $weight);
                    } elseif (str_contains($weight, ',')) {
                        $weight = str_replace(',', '.', $weight);
                    }
                }

                return (object) [
                    'item_code' => $get($item, 'item', '-'),
                    'weight_kg' => (float) $weight,
                    'operator' => $get($item, 'operator', ''),
                    'mode' => $get($item, 'mode', ''),
                ];
            });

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
        // ----------------------------------------------------

        $data['activeReport'] = $activeReport;
        $data['actReport'] = $activeReport;
        $data['printedBy'] = Auth::user()?->name ?? ($data['supervisorName'] ?? '-');
        $data['printTimestamp'] = Carbon::now()->format('d.m.Y H:i');

        // Kirim data hasil mapping Report 7 ke halaman print
        dd([
            'source_report7' => $data['report7'][0] ?? null,
            'mapped_report7' => $report7Groups->first(),
        ]);
        $data['report7Groups'] = $report7Groups;

        return view('bds.certificate-print', $data);
    }
}
