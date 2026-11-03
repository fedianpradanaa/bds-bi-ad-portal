<?php

namespace App\Services\Bds;

use App\Models\Bds\EventRecord1;
use App\Models\Bds\EventRecord2;
use App\Models\Bds\EventRecord3;
use App\Models\Bds\EventRecord4;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class BdsReportDataService
{
    protected function isManualMode(?string $mode): bool
    {
        $clean = strtoupper(trim($mode ?? ''));

        return str_starts_with($clean, 'MANUAL') || str_contains($clean, 'MANUAL');
    }

    /**
     * Check whether a record uses Automatic mode.
     */
    protected function isAutomaticMode(?string $mode): bool
    {
        $clean = strtoupper(trim($mode ?? ''));

        return str_starts_with($clean, 'AUTOMATIC');
    }

    /**
     * Filter records to include Automatic mode only.
     */
    protected function filterAutomaticMode(Collection $rows): Collection
    {
        return $rows
            ->filter(function ($row) {
                return $this->isAutomaticMode(
                    $this->getField(
                        $row,
                        'transport_mode',
                        'TransportMode'
                    )
                );
            })
            ->values();
    }

    protected function safeFloat($value): float
    {
        if ($value === null || trim((string) $value) === '') {
            return 0.0;
        }
        $clean = str_replace(',', '', trim((string) $value));

        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    protected function parseTs(?string $ts): ?Carbon
    {
        if (! $ts) {
            return null;
        }
        try {
            return Carbon::parse($ts);
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function fmtDatetime(?Carbon $d): string
    {
        if (! $d) {
            return '-';
        }
        $hour12 = $d->format('g');
        $ampm = $d->format('A');

        return "{$d->month}/{$d->day}/{$d->year} {$hour12}:{$d->format('i:s')} {$ampm}";
    }

    protected function fmtDuration(float $seconds): string
    {
        $seconds = (int) round($seconds);
        $h = floor($seconds / 3600);
        $m = floor(($seconds % 3600) / 60);
        $s = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }

    protected function fmtNumber(float $n, int $decimals = 0): string
    {
        return number_format($n, $decimals, '.', ',');
    }

    protected function getField($r, string $snake, string $pascal)
    {
        if (! $r) {
            return null;
        }
        if (is_object($r)) {
            if (isset($r->{$snake})) {
                return $r->{$snake};
            }
            if (isset($r->{$pascal})) {
                return $r->{$pascal};
            }
            try {
                $val = $r->getAttribute($snake);
                if ($val !== null) {
                    return $val;
                }
                $val = $r->getAttribute($pascal);
                if ($val !== null) {
                    return $val;
                }
            } catch (\Throwable $e) {
            }
        }

        return null;
    }

    protected function dedupLatestByBatchTray(Collection $rows): Collection
    {
        $latestTs = [];
        $latestRow = [];

        foreach ($rows as $r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $tray = $this->getField($r, 'tray_id', 'TrayID');
            $key = $batch.'|'.$tray;
            $ts = $this->parseTs($this->getField($r, 'timestamp', 'Timestamp'));

            if (! $ts) {
                $latestRow[$key] = $r;

                continue;
            }

            if (! isset($latestTs[$key]) || $ts->greaterThan($latestTs[$key])) {
                $latestTs[$key] = $ts;
                $latestRow[$key] = $r;
            }
        }

        return collect(array_values($latestRow));
    }

    protected function queryRecordsForDate($modelClass, string $dateInput): Collection
    {
        try {
            $carbonDate = str_contains($dateInput, '.')
                ? Carbon::createFromFormat('d.m.Y', $dateInput)
                : (str_contains($dateInput, '-') && strlen(explode('-', $dateInput)[0]) === 4
                    ? Carbon::createFromFormat('Y-m-d', $dateInput)
                    : Carbon::parse($dateInput));
        } catch (\Exception $e) {
            $carbonDate = Carbon::parse($dateInput);
        }

        $y = $carbonDate->format('Y');
        $m = $carbonDate->format('m');
        $d = $carbonDate->format('d');

        return $modelClass::all()->filter(function ($r) use ($y, $m, $d) {
            $ts = $this->parseTs($this->getField($r, 'timestamp', 'Timestamp'));
            if (! $ts) {
                return false;
            }

            return $ts->year == $y && $ts->month == $m && $ts->day == $d;
        });
    }

    protected function parseItemDenoFields(string $itemNumber): array
    {
        if ($itemNumber === '' || strlen($itemNumber) < 8) {
            return [null, null, null];
        }

        // Match the Python parse_item_deno_fields() implementation.
        $denoCode = $itemNumber[5];
        $denoType = substr($itemNumber, -1);
        $emissionCode = substr($itemNumber, 6, 2);

        return [$denoCode, $denoType, $emissionCode];
    }

    protected function buildVwRoboticArmTray(Collection $er2, Collection $er3): Collection
    {
        // ER2: retain the latest timestamp per pallet, batch, and tray.
        $event2max = [];

        foreach ($er2 as $r) {
            $palletId = $this->getField($r, 'pallet_id', 'PalletID');
            $batchNum = $this->getField($r, 'batch_number', 'BatchNumber');
            $trayId = $this->getField($r, 'tray_id', 'TrayID');

            $key = $palletId.'|'.$batchNum.'|'.$trayId;
            $ts = $this->parseTs(
                $this->getField($r, 'timestamp', 'Timestamp')
            );

            if (
                $ts &&
                (! isset($event2max[$key]) ||
                    $ts->greaterThan($event2max[$key]))
            ) {
                $event2max[$key] = $ts;
            }
        }

        // Report 5 must only include automatic events.
        $automaticEr3 = $er3->filter(function ($r) {
            return strtoupper(trim((string) $this->getField(
                $r,
                'transport_mode',
                'TransportMode'
            ))) === 'AUTOMATIC_STAND_ALONE';
        });

        // Group automatic events by batch and pallet.
        $groups = $automaticEr3->groupBy(
            fn ($r) => $this->getField($r, 'batch_number', 'BatchNumber')
                .'|'
                .$this->getField($r, 'master_hu_id', 'MasterHuId')
        );

        $vwRows = collect();

        foreach ($groups as $gRows) {
            $timed = $gRows->map(function ($r) {
                return [
                    'row' => $r,
                    'ts' => $this->parseTs(
                        $this->getField($r, 'timestamp', 'Timestamp')
                    ),
                ];
            })
                ->filter(fn ($item) => $item['ts'] instanceof Carbon)
                ->sortBy(fn ($item) => $item['ts']->timestamp)
                ->values();

            $previousTimestamp = null;

            foreach ($timed as $item) {
                $r = $item['row'];
                $ts = $item['ts'];

                if ($previousTimestamp !== null) {
                    // Continue from the previous automatic ER3 event.
                    $startTime = $previousTimestamp->copy();
                } else {
                    // First automatic ER3 event: use its matching ER2 timestamp.
                    $masterHuId = $this->getField(
                        $r,
                        'master_hu_id',
                        'MasterHuId'
                    );
                    $batchNum = $this->getField(
                        $r,
                        'batch_number',
                        'BatchNumber'
                    );
                    $huId = $this->getField($r, 'hu_id', 'HuId');

                    $e2key = $masterHuId.'|'.$batchNum.'|'.$huId;
                    $er2Timestamp = $event2max[$e2key] ?? null;

                    // Never allow an ER2 timestamp later than its ER3 event.
                    $startTime = (
                        $er2Timestamp instanceof Carbon &&
                        $er2Timestamp->lessThanOrEqualTo($ts)
                    )
                        ? $er2Timestamp->copy()
                        : $ts->copy();
                }

                $arr = is_object($r) ? clone $r : (object) $r;
                $arr->StartTime = $startTime;
                $arr->EndTime = $ts->copy();

                $vwRows->push($arr);

                $previousTimestamp = $ts->copy();
            }
        }

        return $vwRows;
    }

    protected function buildVwRoboticArmTrayUniversal(Collection $er2, Collection $er3): Collection
    {
        // ER2: Simpan timestamp terbaru per pallet, batch, dan tray.
        $event2max = [];

        foreach ($er2 as $r) {
            $palletId = $this->getField($r, 'pallet_id', 'PalletID');
            $batchNum = $this->getField($r, 'batch_number', 'BatchNumber');
            $trayId = $this->getField($r, 'tray_id', 'TrayID');

            $key = $palletId.'|'.$batchNum.'|'.$trayId;
            $ts = $this->parseTs(
                $this->getField($r, 'timestamp', 'Timestamp')
            );

            if (
                $ts &&
                (! isset($event2max[$key]) ||
                    $ts->greaterThan($event2max[$key]))
            ) {
                $event2max[$key] = $ts;
            }
        }

        // Universal: Izinkan semua mode (Automatic & Manual) yang memiliki batch valid.
        $validEr3 = $er3->filter(function ($r) {
            $batch = trim((string) $this->getField($r, 'batch_number', 'BatchNumber'));

            return $batch !== '';
        });

        // Group event berdasarkan batch, transport_mode, dan master_hu_id (aman untuk data manual yang pallet-nya kosong).
        $groups = $validEr3->groupBy(
            fn ($r) => strtoupper(trim((string) $this->getField($r, 'batch_number', 'BatchNumber')))
                .'|'.strtoupper(trim((string) $this->getField($r, 'transport_mode', 'TransportMode')))
                .'|'.trim((string) $this->getField($r, 'master_hu_id', 'MasterHuId'))
        );

        $vwRows = collect();

        foreach ($groups as $gRows) {
            $timed = $gRows->map(function ($r) {
                return [
                    'row' => $r,
                    'ts' => $this->parseTs(
                        $this->getField($r, 'timestamp', 'Timestamp')
                    ),
                ];
            })
                ->filter(fn ($item) => $item['ts'] instanceof Carbon)
                ->sortBy(fn ($item) => $item['ts']->timestamp)
                ->values();

            $previousTimestamp = null;

            foreach ($timed as $item) {
                $r = $item['row'];
                $ts = $item['ts'];

                if ($previousTimestamp !== null) {
                    $startTime = $previousTimestamp->copy();
                } else {
                    $masterHuId = $this->getField(
                        $r,
                        'master_hu_id',
                        'MasterHuId'
                    );
                    $batchNum = $this->getField(
                        $r,
                        'batch_number',
                        'BatchNumber'
                    );
                    $huId = $this->getField($r, 'hu_id', 'HuId');

                    $e2key = $masterHuId.'|'.$batchNum.'|'.$huId;
                    $er2Timestamp = $event2max[$e2key] ?? null;

                    $startTime = (
                        $er2Timestamp instanceof Carbon &&
                        $er2Timestamp->lessThanOrEqualTo($ts)
                    )
                        ? $er2Timestamp->copy()
                        : $ts->copy();
                }

                $arr = is_object($r) ? clone $r : (object) $r;
                $arr->StartTime = $startTime;
                $arr->EndTime = $ts->copy();

                $vwRows->push($arr);

                $previousTimestamp = $ts->copy();
            }
        }

        return $vwRows;
    }

    protected function buildEr2TransportLookup(Collection $er2): array
    {
        $lookup = [];
        foreach ($er2 as $r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $pallet = $this->getField($r, 'pallet_id', 'PalletID');
            $tray = $this->getField($r, 'tray_id', 'TrayID');
            $key = $batch.'|'.$pallet.'|'.$tray;
            if (! isset($lookup[$key])) {
                $lookup[$key] = $this->getField($r, 'transport_id', 'TransportID') ?? '';
            }
        }

        return $lookup;
    }

    protected function buildEr2TransportLookup2Key(Collection $er2): array
    {
        $lookup = [];
        foreach ($er2 as $r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $tray = $this->getField($r, 'tray_id', 'TrayID');
            $key = $batch.'|'.$tray;
            if (! isset($lookup[$key])) {
                $lookup[$key] = $this->getField($r, 'transport_id', 'TransportID') ?? '';
            }
        }

        return $lookup;
    }

    protected function buildEr2TimestampLookup(Collection $er2): array
    {
        $lookup = [];

        foreach ($er2 as $r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $pallet = $this->getField($r, 'pallet_id', 'PalletID');
            $tray = $this->getField($r, 'tray_id', 'TrayID');
            $timestamp = $this->getField($r, 'timestamp', 'Timestamp');

            $key = $batch.'|'.$pallet.'|'.$tray;

            if ($timestamp !== null && ! isset($lookup[$key])) {
                $lookup[$key] = $timestamp;
            }
        }

        return $lookup;
    }

    protected function filterValidRows(Collection $rows, array $requiredFields): Collection
    {
        return $rows->filter(function ($r) use ($requiredFields) {
            foreach ($requiredFields as $field) {
                $snake = Str::snake($field);
                $val = $this->getField($r, $snake, $field);
                if (empty(trim((string) $val))) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Report 1: Transfer Unit Per Batch
     */
    public function computeReport1(string $date): array
    {
        $er1Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord1::class, $date)
        );

        $er2Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord2::class, $date)
        );

        $er3Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord3::class, $date)
        );

        $er1 = $er1Raw->filter(function ($r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $ts = $this->getField($r, 'timestamp', 'Timestamp');
            $item = $this->getField($r, 'item_number', 'ItemNumber');
            $tray = $this->getField($r, 'tray_id', 'TrayID');

            return ! empty(trim((string) $batch))
                && ! empty(trim((string) $ts))
                && ! empty(trim((string) $item))
                && ! empty(trim((string) $tray));
        });
        $er1 = $this->dedupLatestByBatchTray($er1);

        $er2 = $er2Raw->filter(function ($r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $ts = $this->getField($r, 'timestamp', 'Timestamp');
            $tray = $this->getField($r, 'tray_id', 'TrayID');

            return ! empty(trim((string) $batch))
                && ! empty(trim((string) $ts))
                && ! empty(trim((string) $tray));
        });
        $er2 = $this->dedupLatestByBatchTray($er2);

        $er3 = $er3Raw->filter(function ($r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $hu = $this->getField($r, 'hu_id', 'HuId');

            return ! empty(trim((string) $batch))
                && ! empty(trim((string) $hu));
        });

        $er1ByBatch = $er1->groupBy(fn ($r) => strtoupper(trim($this->getField($r, 'batch_number', 'BatchNumber'))));
        $er2ByBatch = $er2->groupBy(fn ($r) => strtoupper(trim($this->getField($r, 'batch_number', 'BatchNumber'))));
        $er3ByBatch = $er3->groupBy(fn ($r) => strtoupper(trim($this->getField($r, 'batch_number', 'BatchNumber'))));

        $rows = [];
        $batchNumbers = $er1ByBatch->keys()->sort(function ($a, $b) use ($er1ByBatch) {
            $tsA = $er1ByBatch[$a]->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->first()?->timestamp ?? 0;
            $tsB = $er1ByBatch[$b]->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->first()?->timestamp ?? 0;

            return $tsA <=> $tsB;
        });

        $i = 1;
        foreach ($batchNumbers as $batch) {
            $bRowsEr1 = $er1ByBatch[$batch];
            $bRowsEr2 = $er2ByBatch[$batch] ?? collect();
            $bRowsEr3 = $er3ByBatch[$batch] ?? collect();

            $mulai = $bRowsEr1->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->first();
            $selesai = $bRowsEr2->isNotEmpty()
                ? $bRowsEr2->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->last()
                : $mulai;

            $durasiS = 0.0;
            if ($mulai instanceof Carbon && $selesai instanceof Carbon) {
                $durasiS = (float) max(0.0, $selesai->getTimestamp() - $mulai->getTimestamp());
            }

            $er3BatchWeight = $bRowsEr3->sum(fn ($r) => $this->safeFloat($this->getField($r, 'weight', 'Weight')));
            $throughput = ($durasiS > 0) ? (($er3BatchWeight / 1000) * 3600 / $durasiS) : 0.0;

            $byItem = $bRowsEr1->groupBy(fn ($r) => $this->getField($r, 'item_number', 'ItemNumber'));
            $items = [];
            $batchTotalBerat = 0.0;

            foreach ($byItem as $itemNumber => $itemRows) {
                if (empty(trim((string) $itemNumber))) {
                    continue;
                }
                $first = $itemRows->first();
                $mode = $this->getField($first, 'transport_mode', 'TransportMode') ?? '';
                $operator = $this->getField($first, 'source_client', 'SourceClient') ?? '';

                $trayIds = $itemRows->map(function ($r) {
                    $t = $this->getField($r, 'tray_id', 'TrayID');

                    return strtoupper(trim((string) $t));
                })->unique()->filter()->toArray();

                $matchedWeight = $bRowsEr3->filter(function ($r) use ($trayIds) {
                    $hu = $this->getField($r, 'hu_id', 'HuId');
                    $huId = strtoupper(trim((string) $hu));

                    return in_array($huId, $trayIds, true);
                })->sum(function ($r) {
                    $w = $this->getField($r, 'weight', 'Weight');

                    return $this->safeFloat($w);
                });

                $berat = $matchedWeight / 1000.0;
                $batchTotalBerat += $berat;

                $items[] = [
                    'item' => $itemNumber,
                    'mode' => $mode,
                    'operator' => $operator,
                    'beratTotal' => $this->fmtNumber($berat, 2).' Kg',
                ];
            }

            $rows[] = [
                'no' => $i++,
                'mulai' => $this->fmtDatetime($mulai),
                'selesai' => $this->fmtDatetime($selesai),
                'durasi' => $this->fmtDuration($durasiS),
                'throughput' => $this->fmtNumber($throughput, 2).' Kantong/J',
                'noBatch' => $batch,
                'items' => $items,
                'batchTotal' => $this->fmtNumber($batchTotalBerat, 2).' Kg',
            ];
        }

        return ['date' => $date, 'rows' => $rows];
    }

    /**
     * Report 2: Transfer Unit Per Pallet
     */
    public function computeReport2(string $date): array
    {
        $er1Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord1::class, $date)
        );

        $er2Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord2::class, $date)
        );

        $er3Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord3::class, $date)
        );

        $er1 = $this->dedupLatestByBatchTray($er1Raw->filter(function ($r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $pallet = $this->getField($r, 'pallet_id', 'PalletID');

            return ! empty(trim((string) $batch)) && ! empty(trim((string) $pallet));
        }));

        $er2 = $this->dedupLatestByBatchTray($er2Raw->filter(function ($r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $pallet = $this->getField($r, 'pallet_id', 'PalletID');

            return ! empty(trim((string) $batch)) && ! empty(trim((string) $pallet));
        }));

        $er3 = $er3Raw->filter(function ($r) {
            $batch = $this->getField($r, 'batch_number', 'BatchNumber');
            $masterHu = $this->getField($r, 'master_hu_id', 'MasterHuId');

            return ! empty(trim((string) $batch)) && ! empty(trim((string) $masterHu));
        });

        $er1ByKey = $er1->groupBy(fn ($r) => strtoupper(trim($this->getField($r, 'batch_number', 'BatchNumber'))).'|'.strtoupper(trim($this->getField($r, 'pallet_id', 'PalletID'))));
        $er2ByKey = $er2->groupBy(fn ($r) => strtoupper(trim($this->getField($r, 'batch_number', 'BatchNumber'))).'|'.strtoupper(trim($this->getField($r, 'pallet_id', 'PalletID'))));
        $er3ByBatch = $er3->groupBy(fn ($r) => strtoupper(trim($this->getField($r, 'batch_number', 'BatchNumber'))));

        $rows = [];
        $totalTray = 0.0;
        $totalDurationS = 0.0;
        $throughputs = [];

        $keys = $er1ByKey->keys()->sort(function ($a, $b) use ($er1ByKey) {
            $tsA = $er1ByKey[$a]->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->first()?->timestamp ?? 0;
            $tsB = $er1ByKey[$b]->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->first()?->timestamp ?? 0;

            return $tsA <=> $tsB;
        });

        foreach ($keys as $key) {
            [$batch, $pallet] = explode('|', $key);
            $bEr1 = $er1ByKey[$key];
            $bEr2 = $er2ByKey[$key] ?? collect();

            $mulai = $bEr1->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->first();
            $selesai = $bEr2->isNotEmpty()
                ? $bEr2->map(fn ($r) => $this->parseTs($this->getField($r, 'timestamp', 'Timestamp')))->filter()->sort()->last()
                : $mulai;

            $durasiS = 0.0;
            if ($mulai instanceof Carbon && $selesai instanceof Carbon) {
                $durasiS = (float) max(0.0, $selesai->getTimestamp() - $mulai->getTimestamp());
            }

            $first = $bEr1->first();
            $transportId = $this->getField($first, 'transport_id', 'TransportID') ?? '';
            $item = $this->getField($first, 'item_number', 'ItemNumber') ?? '';
            $mode = $this->getField($first, 'transport_mode', 'TransportMode') ?? '';

            $trayKantong = $bEr1->sum(fn ($r) => $this->safeFloat($this->getField($r, 'quantity', 'Quantity')));

            $matchedWeight = ($er3ByBatch[$batch] ?? collect())
                ->filter(fn ($r) => strtoupper(trim($this->getField($r, 'master_hu_id', 'MasterHuId'))) === $pallet)
                ->sum(fn ($r) => $this->safeFloat($this->getField($r, 'weight', 'Weight')));

            $throughput = ($durasiS > 0) ? (($matchedWeight / 1000) * 3600 / $durasiS) : 0.0;

            $totalTray += $trayKantong;
            $totalDurationS += $durasiS;
            $throughputs[] = $throughput;

            $rows[] = [
                'noBatch' => $batch,
                'mulai' => $this->fmtDatetime($mulai),
                'selesai' => $this->fmtDatetime($selesai),
                'transportId' => $transportId,
                'palletId' => $pallet,
                'item' => $item,
                'mode' => $mode,
                'trayKantong' => $this->fmtNumber($trayKantong),
                'durasi' => $this->fmtDuration($durasiS),
                'throughput' => $this->fmtNumber($throughput, 2).' Kantong/J',
            ];
        }

        $jumlah = [
            'trayKantong' => $this->fmtNumber($totalTray),
            'durasi' => $this->fmtDuration($totalDurationS),
            'throughput' => $this->fmtNumber(count($throughputs) > 0 ? array_sum($throughputs) / count($throughputs) : 0, 2).' Kantong/J',
        ];

        return ['date' => $date, 'rows' => $rows, 'jumlah' => $jumlah];
    }

    /**
     * Report 3: Robotic Arm Per Batch
     */
    public function computeReport3(string $date): array
    {
        $er2Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord2::class, $date)
        );

        $er3Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord3::class, $date)
        );

        /*
        |--------------------------------------------------------------------------
        | ER2: Filter dan deduplicate berdasarkan batch/tray
        |--------------------------------------------------------------------------
        */
        $er2 = $this->dedupLatestByBatchTray(
            $er2Raw->filter(function ($r) {
                $batch = trim((string) $this->getField(
                    $r,
                    'batch_number',
                    'BatchNumber'
                ));

                return $batch !== '';
            })
        );

        /*
        |--------------------------------------------------------------------------
        | ER3: Exclude MANUAL mode
        |--------------------------------------------------------------------------
        */
        $er3 = $er3Raw->filter(function ($r) {
            $batch = trim((string) $this->getField(
                $r,
                'batch_number',
                'BatchNumber'
            ));

            $mode = $this->getField(
                $r,
                'transport_mode',
                'TransportMode'
            );

            if ($batch === '') {
                return false;
            }

            if ($this->isManualMode($mode)) {
                return false;
            }

            return true;
        });

        /*
        |--------------------------------------------------------------------------
        | Group records by batch
        |--------------------------------------------------------------------------
        */
        $er2ByBatch = $er2->groupBy(function ($r) {
            return strtoupper(trim((string) $this->getField(
                $r,
                'batch_number',
                'BatchNumber'
            )));
        });

        $er3ByBatch = $er3->groupBy(function ($r) {
            return strtoupper(trim((string) $this->getField(
                $r,
                'batch_number',
                'BatchNumber'
            )));
        });

        /*
        |--------------------------------------------------------------------------
        | Get batch numbers from filtered ER3 only
        |--------------------------------------------------------------------------
        */
        $batchNumbers = $er3ByBatch->keys()->sort()->values();

        $rows = [];

        foreach ($batchNumbers as $batchNumber) {
            $bEr2 = $er2ByBatch->get($batchNumber, collect());
            $bEr3 = $er3ByBatch->get($batchNumber, collect());

            /*
            |--------------------------------------------------------------------------
            | Total weight: filtered ER3 only
            |--------------------------------------------------------------------------
            */
            $batchWeightKg = $bEr3->sum(function ($r) {
                return $this->safeFloat(
                    $this->getField($r, 'weight', 'Weight')
                );
            }) / 1000.0;

            /*
            |--------------------------------------------------------------------------
            | Group by item number
            |--------------------------------------------------------------------------
            */
            $byItem = $bEr3->groupBy(function ($r) {
                $itemNumber = $this->getField(
                    $r,
                    'item_number',
                    'ItemNumber'
                );

                return trim((string) ($itemNumber ?? ''));
            });

            foreach ($byItem as $itemNumber => $itemRows) {
                /*
                |--------------------------------------------------------------------------
                | Item weight: filtered ER3 only
                |--------------------------------------------------------------------------
                */
                $berat = $itemRows->sum(function ($r) {
                    return $this->safeFloat(
                        $this->getField($r, 'weight', 'Weight')
                    );
                }) / 1000.0;

                /*
                |--------------------------------------------------------------------------
                | Determine mode from filtered records
                |--------------------------------------------------------------------------
                */
                $mode = $itemRows
                    ->map(function ($r) {
                        return trim((string) $this->getField(
                            $r,
                            'transport_mode',
                            'TransportMode'
                        ));
                    })
                    ->filter()
                    ->unique()
                    ->implode(', ');

                /*
                |--------------------------------------------------------------------------
                | Build report row
                |--------------------------------------------------------------------------
                |
                | Keep the existing output field names used by your report.
                | Add or retain other fields from your original implementation
                | here if the Blade view depends on them.
                |
                */
                $rows[] = [
                    'batch' => $batchNumber,
                    'itemNumber' => $itemNumber,
                    'mode' => $mode,
                    'beratTotal' => $this->fmtNumber($berat, 2).' Kg',
                ];
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Diagnostic: Final output
        |--------------------------------------------------------------------------
        */
        Log::debug('Report 3 - Final Output Diagnostic', [
            'date' => $date,
            'row_count' => count($rows),
            'rows' => array_map(function ($row) {
                return [
                    'batch' => $row['batch'] ?? null,
                    'itemNumber' => $row['itemNumber'] ?? null,
                    'mode' => $row['mode'] ?? null,
                    'beratTotal' => $row['beratTotal'] ?? null,
                ];
            }, $rows),
        ]);

        return [
            'date' => $date,
            'rows' => $rows,
        ];
    }

    /**
     * Report 4: Robotic Arm Per Pallet
     */
    public function computeReport4(string $date): array
    {
        $er2Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord2::class, $date)
        );
        $er3Raw = $this->filterAutomaticMode(
            $this->queryRecordsForDate(EventRecord3::class, $date)
        );

        $er2 = $this->dedupLatestByBatchTray(
            $er2Raw->filter(function ($r) {
                $batch = trim((string) $this->getField($r, 'batch_number', 'BatchNumber'));
                $pallet = trim((string) $this->getField($r, 'pallet_id', 'PalletID'));
                $timestamp = $this->parseTs($this->getField($r, 'timestamp', 'Timestamp'));
                $tray = trim((string) $this->getField($r, 'tray_id', 'TrayID'));

                return $batch !== '' && $pallet !== '' && $timestamp !== null && $tray !== '';
            })
        );

        $er3 = $er3Raw->filter(function ($r) {
            $batch = trim((string) $this->getField($r, 'batch_number', 'BatchNumber'));
            $masterHu = trim((string) $this->getField($r, 'master_hu_id', 'MasterHuId'));
            $timestamp = $this->parseTs($this->getField($r, 'timestamp', 'Timestamp'));

            return $batch !== '' && $masterHu !== '' && $timestamp !== null;
        });

        // Group ER2 and ER3 using the same batch/pallet key as Python.
        $er2ByKey = $er2->groupBy(
            fn ($r) => trim((string) $this->getField($r, 'batch_number', 'BatchNumber'))
                .'|'
                .trim((string) $this->getField($r, 'pallet_id', 'PalletID'))
        );

        $er3ByKey = $er3->groupBy(
            fn ($r) => trim((string) $this->getField($r, 'batch_number', 'BatchNumber'))
                .'|'
                .trim((string) $this->getField($r, 'master_hu_id', 'MasterHuId'))
        );

        // Sort pallets by their earliest ER3 timestamp.
        $keys = $er3ByKey->keys()->sort(function ($a, $b) use ($er3ByKey) {
            $getEarliestTimestamp = function ($key) use ($er3ByKey) {
                return $er3ByKey[$key]
                    ->map(fn ($r) => $this->parseTs(
                        $this->getField($r, 'timestamp', 'Timestamp')
                    ))
                    ->filter()
                    ->sort()
                    ->first()?->getTimestamp() ?? 0;
            };

            return $getEarliestTimestamp($a) <=> $getEarliestTimestamp($b);
        });

        $rows = [];
        $totalTray = 0.0;
        $totalDurationS = 0.0;
        $throughputs = [];

        foreach ($keys as $key) {
            [$batch, $pallet] = explode('|', $key, 2);

            $bEr3 = $er3ByKey[$key];
            $bEr2 = $er2ByKey[$key] ?? collect();

            // Start = earliest ER2 timestamp; if no ER2, earliest ER3 timestamp.
            $er2Start = $bEr2
                ->map(fn ($r) => $this->parseTs(
                    $this->getField($r, 'timestamp', 'Timestamp')
                ))
                ->filter()
                ->sort()
                ->first();

            $er3Times = $bEr3
                ->map(fn ($r) => $this->parseTs(
                    $this->getField($r, 'timestamp', 'Timestamp')
                ))
                ->filter()
                ->sort();

            $mulai = $er2Start ?? $er3Times->first();
            $selesai = $er3Times->last();

            // Duration in seconds = end timestamp - start timestamp.
            $durasiS = 0.0;

            if ($mulai instanceof Carbon && $selesai instanceof Carbon) {
                $durasiS = (float) max(
                    0,
                    $selesai->getTimestamp() - $mulai->getTimestamp()
                );
            }

            // Use the first ER3 row for item and transport mode, as in Python.
            $firstEr3 = $bEr3->first();

            $item = $this->getField($firstEr3, 'item_number', 'ItemNumber') ?? '';
            $mode = $this->getField($firstEr3, 'transport_mode', 'TransportMode') ?? '';

            // Prefer ER2 rows matching the ER3 item; otherwise use all ER2 rows.
            $matchingEr2 = $bEr2->filter(
                fn ($r) => $this->getField($r, 'item_number', 'ItemNumber') == $item
            );

            $transportSource = $matchingEr2->isNotEmpty()
                ? $matchingEr2->first()
                : $bEr2->first();

            $transportId = $transportSource
                ? ($this->getField($transportSource, 'transport_id', 'TransportID') ?? '')
                : '';

            // Total quantity from ER2.
            $trayKantong = (float) $bEr2->sum(
                fn ($r) => $this->safeFloat(
                    $this->getField($r, 'quantity', 'Quantity')
                )
            );

            // Total weight from ER3.
            $weightSum = (float) $bEr3->sum(
                fn ($r) => $this->safeFloat(
                    $this->getField($r, 'weight', 'Weight')
                )
            );

            // Throughput = (weight in kg / duration in seconds) * 3600.
            $throughput = $durasiS > 0
                ? (($weightSum / 1000) * 3600 / $durasiS)
                : 0.0;

            $totalTray += $trayKantong;
            $totalDurationS += $durasiS;
            $throughputs[] = $throughput;

            // Keep the Python output fields and add numeric fields for Blade.
            $rows[] = [
                // Fields matching the Python output.
                'noBatch' => $batch,
                'mulai' => $this->fmtDatetime($mulai),
                'selesai' => $this->fmtDatetime($selesai),
                'transportId' => $transportId,
                'palletId' => $pallet,
                'item' => $item,
                'mode' => $mode,
                'trayKantong' => $this->fmtNumber($trayKantong),
                'durasi' => $this->fmtDuration($durasiS),
                'throughput' => $this->fmtNumber($throughput, 2).' Kantong/J',

                // Numeric values for calculations in Blade.
                'quantity' => $trayKantong,
                'duration_seconds' => $durasiS,
                'throughput_value' => $throughput,

                // Snake_case aliases for Blade properties, if required.
                'batch_id' => $batch,
                'start_time' => $this->fmtDatetime($mulai),
                'end_time' => $this->fmtDatetime($selesai),
                'transport_id' => $transportId,
                'pallet_id' => $pallet,
                'item_code' => $item,
                'transport_mode' => $mode,
                'duration_formatted' => $this->fmtDuration($durasiS),
                'throughput_formatted' => $this->fmtNumber($throughput, 2).' Kantong/J',
            ];
        }

        // Summary: sum quantities and durations, average pallet throughput.
        $jumlah = [
            'trayKantong' => $this->fmtNumber($totalTray),
            'durasi' => $this->fmtDuration($totalDurationS),
            'throughput' => $this->fmtNumber(
                count($throughputs) > 0
                    ? array_sum($throughputs) / count($throughputs)
                    : 0,
                2
            ).' Kantong/J',
        ];

        return [
            'date' => $date,
            'rows' => $rows,
            'jumlah' => $jumlah,
        ];
    }

    /**
     * Report 5: Robotic Arm Per Tray
     */
    public function computeReport5(
        Collection $vwRows,
        array $er2TransportLookup,
        array $er2TimestampLookup
    ): array {
        $filtered = $vwRows
            ->filter(fn ($r) => $this->isAutomaticMode(
                $this->getField($r, 'transport_mode', 'TransportMode')
            ))
            ->filter(fn ($r) => $this->parseTs(
                $this->getField($r, 'StartTime', 'StartTime')
            ) !== null && $this->parseTs(
                $this->getField($r, 'EndTime', 'EndTime')
            ) !== null)
            ->sortBy(fn ($r) => $this->parseTs(
                $this->getField($r, 'StartTime', 'StartTime')
            )?->timestamp ?? 0)
            ->values();

        $rows = [];
        $totalTray = 0.0;
        $totalDurationS = 0.0;
        $throughputs = [];

        foreach ($filtered as $r) {
            $batchNum = $this->getField(
                $r,
                'batch_number',
                'BatchNumber'
            );

            $palletId = $this->getField(
                $r,
                'master_hu_id',
                'MasterHuId'
            );

            $huId = $this->getField(
                $r,
                'hu_id',
                'HuId'
            );

            $lookupKey = $batchNum.'|'.$palletId.'|'.$huId;

            $start = $this->parseTs(
                $this->getField($r, 'StartTime', 'StartTime')
            );

            $end = $this->parseTs(
                $this->getField($r, 'EndTime', 'EndTime')
            );

            if ($start === null || $end === null) {
                continue;
            }

            // Calculate duration without abs() or max().
            $durasiS = (float) (
                $end->getTimestamp() - $start->getTimestamp()
            );

            // Convert weight from grams to kilograms.
            // Preserve negative and zero values.
            $trayKantong = $this->safeFloat(
                $this->getField($r, 'weight', 'Weight')
            ) / 1000.0;

            $transportId = $er2TransportLookup[$lookupKey] ?? '';

            // Sum all tray weights, including negative and zero values.
            $totalTray += $trayKantong;

            // Sum only positive durations.
            if ($durasiS > 0) {
                $totalDurationS += $durasiS;
            }

            // Calculate throughput per tray.
            $throughput = $durasiS > 0
                ? ($trayKantong * 3600 / $durasiS)
                : 0.0;

            // Store each tray's throughput for the average.
            $throughputs[] = $throughput;

            $rows[] = [
                'noBatch' => $batchNum,
                'palletId' => $palletId,
                'mulai' => $this->fmtDatetime($start),
                'selesai' => $this->fmtDatetime($end),
                'transportId' => $transportId,
                'trayId' => $huId,
                'item' => $this->getField(
                    $r,
                    'item_number',
                    'ItemNumber'
                ) ?? '',
                'mode' => $this->getField(
                    $r,
                    'transport_mode',
                    'TransportMode'
                ) ?? '',
                'trayKantong' => $this->fmtNumber(
                    $trayKantong,
                    2
                ).' Kg',
                'durasi' => $this->fmtDuration($durasiS),
                'throughput' => $this->fmtNumber(
                    $throughput,
                    2
                ).' Kantong/J',
                'weight_kg' => $trayKantong,
                'duration_seconds' => $durasiS,
                'throughput_value' => $throughput,
            ];
        }

        // Average throughput across all tray rows.
        $totalThroughput = count($throughputs) > 0
            ? array_sum($throughputs) / count($throughputs)
            : 0.0;

        $jumlah = [
            'trayKantong' => $this->fmtNumber(
                $totalTray,
                2
            ).' Kg',
            'durasi' => $this->fmtDuration($totalDurationS),
            'throughput' => $this->fmtNumber(
                $totalThroughput,
                2
            ).' Kantong/J',
        ];

        return [
            'rows' => $rows,
            'jumlah' => $jumlah,
        ];
    }

    /**
     * Report 6: Feeder Unit Per Tray
     *
     * Mendukung Automatic dan Manual.
     * Waktu minimum dikelompokkan berdasarkan Batch + TransportMode.
     */
    public function computeReport6(
        Collection $vwRows,
        array $er2TransportLookup2Key,
        array $denoLookup
    ): array {
        $ordered = $vwRows
            ->filter(fn ($r) => $this->parseTs(
                $this->getField($r, 'EndTime', 'EndTime')
            ) !== null)
            ->sortBy(fn ($r) => $this->parseTs(
                $this->getField($r, 'EndTime', 'EndTime')
            )->getTimestamp())
            ->values();

        $rows = [];
        $totalTray = 0.0;
        $totalDurationS = 0.0;
        $totalSejumlah = 0.0;
        $throughputs = [];

        // Legacy lookup: batch => earliest finish.
        $minSelesaiByBatch = [];

        // New lookup: normalized batch + mode => earliest finish.
        $minSelesaiByBatchMode = [];

        foreach ($ordered as $r) {
            $mulai = $this->parseTs(
                $this->getField($r, 'EndTime', 'EndTime')
            );

            if (! $mulai) {
                continue;
            }

            $selesai = $mulai->copy()->addSeconds(2);
            $durasiS = 2.0;

            $batchNum = trim((string) $this->getField(
                $r,
                'batch_number',
                'BatchNumber'
            ));

            if ($batchNum === '') {
                continue;
            }

            $mode = trim((string) (
                $this->getField($r, 'transport_mode', 'TransportMode') ?? ''
            ));

            $normalizedBatch = strtoupper($batchNum);
            $normalizedMode = strtoupper($mode);
            $batchModeKey = $normalizedBatch.'||'.$normalizedMode;

            $palletId = $this->getField($r, 'master_hu_id', 'MasterHuId');
            $huId = $this->getField($r, 'hu_id', 'HuId');

            $weightKg = $this->safeFloat(
                $this->getField($r, 'weight', 'Weight')
            ) / 1000.0;

            $throughput = $weightKg * 3600 / $durasiS;

            // Transport lookup: BatchNumber + HuId.
            $transportKey = $batchNum.'|'.$huId;
            $transportId = $er2TransportLookup2Key[$transportKey] ?? '';

            $itemNumber = trim((string) (
                $this->getField($r, 'item_number', 'ItemNumber') ?? ''
            ));

            [$denoCode, $denoType] = $this->parseItemDenoFields($itemNumber);

            $denoKey = $denoCode.'|'.$denoType;
            $denoRow = $denoCode !== ''
                ? ($denoLookup[$denoKey] ?? null)
                : null;

            $sejumlahStr = '';

            if (
                is_array($denoRow)
                && isset($denoRow['Quantity'])
                && is_numeric($denoRow['Quantity'])
            ) {
                $qty = $this->safeFloat(
                    $this->getField($r, 'quantity', 'Quantity')
                );

                $sejumlahVal = $qty * (float) $denoRow['Quantity'];

                $sejumlahStr = $this->fmtNumber($sejumlahVal).' bilyet';
                $totalSejumlah += $sejumlahVal;
            }

            // Earliest finish per batch + mode.
            if (
                ! isset($minSelesaiByBatchMode[$batchModeKey])
                || $selesai->lessThan($minSelesaiByBatchMode[$batchModeKey])
            ) {
                $minSelesaiByBatchMode[$batchModeKey] = $selesai->copy();
            }

            // Backward-compatible earliest finish per batch.
            if (
                ! isset($minSelesaiByBatch[$batchNum])
                || $selesai->lessThan($minSelesaiByBatch[$batchNum])
            ) {
                $minSelesaiByBatch[$batchNum] = $selesai->copy();
            }

            $totalTray += $weightKg;
            $totalDurationS += $durasiS;
            $throughputs[] = $throughput;

            $rows[] = [
                'noBatch' => $batchNum,
                'palletId' => $palletId ?? '',
                'mulai' => $this->fmtDatetime($mulai),
                'selesai' => $this->fmtDatetime($selesai),
                'transportId' => $transportId,
                'trayId' => $huId ?? '',
                'item' => $itemNumber,
                'mode' => $mode,
                'trayKantong' => $this->fmtNumber($weightKg, 2).' Kg',
                'sejumlah' => $sejumlahStr,
                'durasi' => $this->fmtDuration($durasiS),
                'throughput' => $this->fmtNumber($throughput, 2).' Kantong/J',

                // Raw fields for debugging or downstream calculations.
                'weight_kg' => $weightKg,
                'duration_seconds' => $durasiS,
                'throughput_value' => $throughput,
                'batch_mode_key' => $batchModeKey,
            ];
        }

        $averageThroughput = count($throughputs) > 0
            ? array_sum($throughputs) / count($throughputs)
            : 0.0;

        $jumlah = [
            'trayKantong' => $this->fmtNumber($totalTray, 2).' Kg',
            'sejumlah' => $this->fmtNumber($totalSejumlah).' bilyet',
            'durasi' => $this->fmtDuration($totalDurationS),
            'throughput' => $this->fmtNumber($averageThroughput, 2).' Kantong/J',
        ];

        return [
            'rows' => $rows,
            'jumlah' => $jumlah,
            'min_selesai_by_batch' => $minSelesaiByBatch,
            'min_selesai_by_batch_mode' => $minSelesaiByBatchMode,
        ];
    }

    /**
     * Report 7: Shredder Unit Per Batch
     */
    protected function computeIdleSecondsSum(
        Carbon $mulai,
        Carbon $selesai,
        array $er4Events
    ): float {
        if ($mulai->greaterThanOrEqualTo($selesai)) {
            return 0.0;
        }

        $events = collect($er4Events)
            ->filter(fn ($event) => isset($event['ts']))
            ->sortBy(fn ($event) => $event['ts']->getTimestamp())
            ->values();

        $isIdle = false;
        $startTimestamp = $mulai->getTimestamp();
        $endTimestamp = $selesai->getTimestamp();

        // Tentukan state mesin tepat sebelum atau pada waktu mulai.
        foreach ($events as $event) {
            $timestamp = $event['ts']->getTimestamp();

            if ($timestamp > $startTimestamp) {
                break;
            }

            $state = strtoupper(trim(
                (string) ($event['state'] ?? '')
            ));

            if ($state === 'IDLE_START') {
                $isIdle = true;
            } elseif ($state === 'IDLE_STOP') {
                $isIdle = false;
            }
        }

        $totalIdleSeconds = 0.0;
        $lastTimestamp = $startTimestamp;

        // Hitung durasi ketika mesin berada dalam state IDLE.
        foreach ($events as $event) {
            $timestamp = $event['ts']->getTimestamp();

            if ($timestamp <= $startTimestamp) {
                continue;
            }

            if ($timestamp > $endTimestamp) {
                break;
            }

            $state = strtoupper(trim(
                (string) ($event['state'] ?? '')
            ));

            if ($isIdle) {
                $totalIdleSeconds += max(
                    0,
                    $timestamp - $lastTimestamp
                );
            }

            if ($state === 'IDLE_START') {
                $isIdle = true;
                $lastTimestamp = $timestamp;
            } elseif ($state === 'IDLE_STOP') {
                $isIdle = false;
                $lastTimestamp = $timestamp;
            }
        }

        // Jika sampai waktu selesai mesin masih IDLE.
        if ($isIdle) {
            $totalIdleSeconds += max(
                0,
                $endTimestamp - $lastTimestamp
            );
        }

        return $totalIdleSeconds;
    }

    protected function computeReport7(
        $vwRows,
        array $er4Events,
        array $minSelesaiByBatch = [],
        array $minSelesaiByBatchMode = []
    ): array {
        $groups = collect($vwRows)
            ->filter(function ($row) {
                $batch = trim((string) $this->getField(
                    $row,
                    'batch_number',
                    'BatchNumber'
                ));

                $ts = $this->parseTs(
                    $this->getField($row, 'timestamp', 'Timestamp')
                );

                return $batch !== '' && $ts instanceof Carbon;
            })
            ->groupBy(function ($row) {
                $batch = strtoupper(trim((string) $this->getField(
                    $row,
                    'batch_number',
                    'BatchNumber'
                )));

                $mode = strtoupper(trim((string) $this->getField(
                    $row,
                    'transport_mode',
                    'TransportMode'
                )));

                return $batch.'||'.$mode;
            });

        $events = collect($er4Events)
            ->filter(fn ($event) => ($event['ts'] ?? null) instanceof Carbon
            )
            ->sortBy(fn ($event) => $event['ts']->getTimestamp())
            ->values();

        $rows = [];
        $rawByBatch = [];

        foreach ($groups as $groupKey => $groupRows) {
            $firstRow = $groupRows->first();

            $batch = trim((string) $this->getField(
                $firstRow,
                'batch_number',
                'BatchNumber'
            ));

            $mode = strtoupper(trim((string) $this->getField(
                $firstRow,
                'transport_mode',
                'TransportMode'
            )));

            if ($batch === '') {
                continue;
            }

            $isManual = $this->isManualMode($mode);
            $isAutomatic = $this->isAutomaticMode($mode);

            Log::info('Report 7 mode check', [
                'batch' => $batch,
                'mode' => $mode,
                'is_manual' => $isManual,
                'is_automatic' => $isAutomatic,
                'group_count' => $groupRows->count(),
            ]);

            if (! $isManual && ! $isAutomatic) {
                continue;
            }

            Log::info('Report 7 - Step 1: After Mode Filter', [
                'batch' => $batch,
                'mode' => $mode,
                'group_count' => $groupRows->count(),
            ]);

            $idleEventName = $isManual
                ? 'IDLE_MANUAL'
                : 'IDLE_AUTOMATIC';

            $runningEventName = $isManual
                ? 'MANUAL_RUNNING'
                : 'AUTOMATIC_RUNNING';

            $er3Times = $groupRows
                ->map(fn ($row) => $this->parseTs(
                    $this->getField($row, 'timestamp', 'Timestamp')
                ))
                ->filter(fn ($ts) => $ts instanceof Carbon)
                ->sort()
                ->values();

            Log::info('Report 7 - Step 2: ER3 Timestamps', [
                'batch' => $batch,
                'mode' => $mode,
                'timestamp_count' => $er3Times->count(),
                'first_timestamp' => $er3Times->first()?->toDateTimeString(),
                'last_timestamp' => $er3Times->last()?->toDateTimeString(),
            ]);

            if ($er3Times->isEmpty()) {
                continue;
            }

            /*
             * Report 6 completion is the lower boundary for
             * finding the corresponding ER4 running sequence.
             */
            $batchKey = strtoupper($batch);
            $modeKey = $batchKey.'||'.$mode;

            $boundaryValue = $minSelesaiByBatchMode[$modeKey]
                ?? $minSelesaiByBatchMode[$batch.'||'.$mode]
                ?? $minSelesaiByBatch[$batchKey]
                ?? $minSelesaiByBatch[$batch]
                ?? null;

            $boundary = $boundaryValue !== null
                ? $this->parseTs($boundaryValue)
                : null;

            /*
             * Python logic:
             * 1. Find ONLINE + IDLE_STOP + matching RUNNING event
             *    after the Report 6 completion boundary.
             * 2. Find the next ONLINE + IDLE_START + matching IDLE
             *    event after that running event.
             */
            $runningStart = $events->first(
                function ($event) use (
                    $boundary,
                    $runningEventName
                ) {
                    if (
                        $boundary instanceof Carbon
                        && ! $event['ts']->greaterThan($boundary)
                    ) {
                        return false;
                    }

                    $shredder = strtoupper(trim(
                        (string) ($event['shredder'] ?? '')
                    ));

                    $state = strtoupper(trim(
                        (string) ($event['state'] ?? '')
                    ));

                    $eventName = strtoupper(trim(
                        (string) ($event['event'] ?? '')
                    ));

                    return $shredder === 'ONLINE'
                        && $state === 'IDLE_STOP'
                        && $eventName === $runningEventName;
                }
            );

            $runningEnd = null;

            if ($runningStart !== null) {
                $runningEnd = $events->first(
                    function ($event) use (
                        $runningStart,
                        $idleEventName
                    ) {
                        if (
                            ! $event['ts']->greaterThan(
                                $runningStart['ts']
                            )
                        ) {
                            return false;
                        }

                        $shredder = strtoupper(trim(
                            (string) ($event['shredder'] ?? '')
                        ));

                        $state = strtoupper(trim(
                            (string) ($event['state'] ?? '')
                        ));

                        $eventName = strtoupper(trim(
                            (string) ($event['event'] ?? '')
                        ));

                        return $shredder === 'ONLINE'
                            && $state === 'IDLE_START'
                            && $eventName === $idleEventName;
                    }
                );
            }

            $hasCompleteSequence = $runningStart !== null
                && $runningEnd !== null
                && $runningEnd['ts']->greaterThan(
                    $runningStart['ts']
                );

            if ($hasCompleteSequence) {
                $mulai = $runningStart['ts']->copy();
                $selesai = $runningEnd['ts']->copy();

                // Match Python: running interval has no idle deduction.
                $idleSeconds = 0.0;

                $processSeconds = max(
                    0,
                    $selesai->getTimestamp()
                        - $mulai->getTimestamp()
                );
            } else {
                /*
                 * Fallback only when no complete ER4 sequence exists.
                 * Preserve the batch instead of dropping Manual rows.
                 */
                $mulai = $er3Times->first()->copy();
                $selesai = $er3Times->last()->copy();

                if (! $selesai->greaterThan($mulai)) {
                    $idleSeconds = 0.0;
                    $processSeconds = 0.0;
                } else {
                    $idleSeconds = $this->computeIdleSecondsSum(
                        $mulai,
                        $selesai,
                        $er4Events
                    );

                    $processSeconds = max(
                        0,
                        $selesai->getTimestamp()
                            - $mulai->getTimestamp()
                            - $idleSeconds
                    );
                }
            }

            /*
             * Weight is sourced from ER3.
             * Assumption: ER3 Weight is stored in grams.
             */
            $weightGrams = $groupRows->sum(function ($row) {
                return (float) $this->getField(
                    $row,
                    'weight',
                    'Weight'
                );
            });

            $weightKg = $weightGrams / 1000;

            $throughput = $processSeconds > 0
                ? $weightKg * 3600 / $processSeconds
                : 0.0;

            $items = $groupRows
                ->groupBy(function ($row) {
                    return trim((string) $this->getField(
                        $row,
                        'item',
                        'Item',
                        'item_name',
                        'ItemName'
                    ));
                })
                ->map(function ($itemRows, $itemName) use ($mode) {
                    $itemWeightGrams = $itemRows->sum(
                        fn ($row) => (float) $this->getField(
                            $row,
                            'weight',
                            'Weight'
                        )
                    );

                    return [
                        'item' => $itemName !== '' ? $itemName : '-',
                        'mode' => $mode,
                        'operator' => trim((string) $this->getField(
                            $itemRows->first(),
                            'operator',
                            'Operator'
                        )),
                        'beratTotal' => $itemWeightGrams / 1000,
                    ];
                })
                ->values()
                ->all();

            $reportRow = [
                'no' => 0,
                'mulai' => $mulai->format('H:i:s'),
                'selesai' => $selesai->format('H:i:s'),
                'idle' => gmdate(
                    'H:i:s',
                    (int) round($idleSeconds)
                ),
                'durasi' => gmdate(
                    'H:i:s',
                    (int) round($processSeconds)
                ),
                'throughput' => round($throughput, 2),
                'noBatch' => $batch,
                'mode' => $mode,
                'items' => $items,
                'batchTotal' => round($weightKg, 3),
            ];

            // TAMBAHKAN LOG DI SINI
            Log::info('Report 7 - Step 3: Row Created', [
                'batch' => $batch,
                'mode' => $mode,
                'start' => $mulai->toDateTimeString(),
                'end' => $selesai->toDateTimeString(),
                'duration_seconds' => $processSeconds,
                'weight_kg' => $weightKg,
            ]);

            $rows[] = $reportRow;

            $rawByBatch[$batch.'||'.$mode] = [
                'batch' => $batch,
                'mode' => $mode,
                'mulai' => $mulai,
                'selesai' => $selesai,
                'idle_seconds' => $idleSeconds,
                'duration_seconds' => $processSeconds,
                'weight_kg' => $weightKg,
                'throughput' => $throughput,
            ];
        }

        usort($rows, fn ($a, $b) => strcmp($a['mulai'], $b['mulai'])
        );

        foreach ($rows as $index => &$row) {
            $row['no'] = $index + 1;
        }
        unset($row);

        Log::info('Report 7 - Return Data Check', [
            'total_rows' => count($rows),
            'manual_rows' => collect($rows)
                ->filter(fn ($row) => $this->isManualMode($row['mode'] ?? '')
                )
                ->count(),
            'manual_batches' => collect($rows)
                ->filter(fn ($row) => $this->isManualMode($row['mode'] ?? '')
                )
                ->pluck('noBatch')
                ->values()
                ->all(),
        ]);

        return [
            'rows' => $rows,
            'raw_by_batch' => $rawByBatch,
        ];
    }

    /**
     * Report 8: Shredder Unit Certificate
     */
    public function computeReport8Certificates(
        string $dateDisp,
        Collection $vwRows,
        array $report7RawByBatch,
        array $denoLookup,
        array $emisLookup
    ): array {
        $certificates = [];

        foreach ($report7RawByBatch as $rawKey => $raw) {
            $batch = trim((string) (
                $raw['batch'] ?? explode('||', (string) $rawKey, 2)[0]
            ));

            $mode = trim((string) ($raw['mode'] ?? ''));

            if ($batch === '') {
                continue;
            }

            $normalizedBatch = strtoupper($batch);
            $normalizedMode = strtoupper($mode);

            // Match the same batch AND transport mode.
            $batchRows = $vwRows->filter(function ($r) use (
                $normalizedBatch,
                $normalizedMode
            ) {
                $rowBatch = strtoupper(trim((string) $this->getField(
                    $r,
                    'batch_number',
                    'BatchNumber'
                )));

                $rowMode = strtoupper(trim((string) $this->getField(
                    $r,
                    'transport_mode',
                    'TransportMode'
                )));

                return $rowBatch === $normalizedBatch
                    && $rowMode === $normalizedMode;
            })->values();

            // Do not fall back to another mode: that could mix Automatic and Manual.
            if ($batchRows->isEmpty()) {
                Log::warning('Report 8 skipped: no matching batch/mode rows', [
                    'batch' => $batch,
                    'mode' => $mode,
                    'raw_key' => $rawKey,
                ]);

                continue;
            }

            $mulaiDt = $raw['mulai_dt'] ?? null;
            $selesaiDt = $raw['selesai_dt'] ?? null;

            $page1 = [
                'defaultOperatorSender' => $raw['operator'] ?? '',
            ];

            $page2 = [
                'berat' => $this->fmtNumber(
                    (float) ($raw['batch_total_berat'] ?? 0),
                    2
                ).' Kg',
                'throughput' => $this->fmtNumber(
                    (float) ($raw['throughput'] ?? 0),
                    2
                ).' Kg/J',
                'mulaiDate' => $mulaiDt instanceof Carbon
                    ? $mulaiDt->format('d.m.Y') : '',
                'mulaiTime' => $mulaiDt instanceof Carbon
                    ? $mulaiDt->format('H:i:s') : '',
                'selesaiDate' => $selesaiDt instanceof Carbon
                    ? $selesaiDt->format('d.m.Y') : '',
                'selesaiTime' => $selesaiDt instanceof Carbon
                    ? $selesaiDt->format('H:i:s') : '',
                'idle' => $this->fmtDuration(
                    (float) ($raw['idle_s'] ?? 0)
                ),
                'proses' => $this->fmtDuration(
                    (float) ($raw['proses_s'] ?? 0)
                ),
            ];

            $byItem = $batchRows->groupBy(
                fn ($r) => trim((string) (
                    $this->getField($r, 'item_number', 'ItemNumber') ?? ''
                ))
            );

            $page3Rows = [];
            $sejumlahTotal = 0.0;
            $beratTotal = 0.0;
            $rowNumber = 1;

            foreach ($byItem as $itemNumber => $itemRows) {
                if ($itemNumber === '') {
                    continue;
                }

                [$denoCode, $denoType, $emissionCode] =
                    $this->parseItemDenoFields($itemNumber);

                $denoRow = $denoLookup[$denoCode.'|'.$denoType] ?? null;
                $emissionRow = $emisLookup[$emissionCode] ?? null;

                // Prefer the signed item weight already calculated by Report 7.
                $rawWeight = $raw['item_raw_weights'][$itemNumber]
                    ?? $itemRows->sum(fn ($r) => $this->safeFloat(
                        $this->getField($r, 'weight', 'Weight')
                    ));

                $weightKg = $rawWeight / 1000.0;
                $beratTotal += $weightKg;

                $quantitySum = $itemRows->sum(
                    fn ($r) => $this->safeFloat(
                        $this->getField($r, 'quantity', 'Quantity')
                    )
                );

                $multiplier = (
                    is_array($denoRow)
                    && isset($denoRow['Quantity'])
                    && is_numeric($denoRow['Quantity'])
                )
                    ? (float) $denoRow['Quantity']
                    : 1.0;

                $sejumlahValue = $quantitySum * $multiplier;
                $sejumlahTotal += $sejumlahValue;

                $denoValue = $denoRow['DenoValue']
                    ?? $denoRow['value']
                    ?? null;

                $emissionYear = $emissionRow['EmissionYear']
                    ?? $emissionRow['Year']
                    ?? $emissionRow['year']
                    ?? null;

                if ($denoValue !== null && $emissionYear !== null) {
                    $uangKertas = number_format(
                        round((float) $denoValue),
                        0,
                        '.',
                        ','
                    )." Rupiah ({$emissionYear})";
                } else {
                    $uangKertas = str_contains($itemNumber, 'TIDRKT22')
                        ? '2,000 Rupiah (2022)'
                        : $itemNumber;
                }

                $page3Rows[] = [
                    'no' => $rowNumber++,
                    'item' => $itemNumber,
                    'uangKertas' => $uangKertas,
                    'sejumlah' => $this->fmtNumber($sejumlahValue).' bilyet',
                    'berat' => $this->fmtNumber($weightKg, 2).' Kg',
                ];
            }

            $page3Totals = [
                'sejumlah' => $this->fmtNumber($sejumlahTotal).' bilyet',
                'berat' => $this->fmtNumber($beratTotal, 2).' Kg',
            ];

            $certificates[] = [
                'date' => $dateDisp,
                'noBatch' => $batch,
                'mode' => $mode,
                'certId' => "{$dateDisp}__{$batch}__{$mode}",
                'page1' => $page1,
                'page2' => $page2,
                'page3' => [
                    'rows' => $page3Rows,
                    'totals' => $page3Totals,
                ],
            ];
        }

        return $certificates;
    }

    /**
     * Orchestrator utama untuk merangkum seluruh Report 1 sampai 8 dan dikirim ke Filament Page.
     */
    public function getReportData(
        ?string $date = null,
        ?string $batchId = null,
        ?int $supervisorId = null,
        string $dateFilterMode = 'single',
        ?string $startDate = null,
        ?string $endDate = null,
        ?int $teamLeaderId = null
    ): array {
        if (! $date) {
            $latest = EventRecord3::orderByDesc('timestamp')->first();
            $date = $latest && $latest->timestamp ? Carbon::parse($latest->timestamp)->format('Y-m-d') : Carbon::now()->format('Y-m-d');
        }

        $formattedDateDot = Carbon::parse($date)->format('d.m.Y');
        $formattedDateSlash = Carbon::parse($date)->format('d/m/Y');

        // 1. Report 1 & 2
        $report1Data = $this->computeReport1($date);
        $report2Data = $this->computeReport2($date);

        $batches = collect();
        $batchItemGroups = collect();

        foreach ($report1Data['rows'] as $r) {
            $cleanBatchTotal = (float) str_replace([' Kg', ','], ['', ''], $r['batchTotal']);

            $batches->push((object) [
                'batch_id' => $r['noBatch'],
                'transport_mode' => $r['items'][0]['mode'] ?? 'AUTOMATIC_STAND_ALONE',
                'operator_name' => $r['items'][0]['operator'] ?? 'CCS_BDS',
                'start_time' => $r['mulai'],
                'end_time' => $r['selesai'],
                'duration_seconds' => 0,
                'throughput_ktg_j' => 0,
                'total_weight_kg' => $cleanBatchTotal,
                'total_bags' => 0,
                'idle_duration_seconds' => 0,
            ]);

            $itemsColl = collect();
            foreach ($r['items'] as $item) {
                $cleanItemWeight = (float) str_replace([' Kg', ','], ['', ''], $item['beratTotal']);
                $itemsColl->push((object) [
                    'item_code' => $item['item'],
                    'mode' => $item['mode'],
                    'operator' => $item['operator'],
                    'weight_kg' => $cleanItemWeight,
                ]);
            }

            $batchItemGroups->push((object) [
                'no' => $r['no'],
                'batch_id' => $r['noBatch'],
                'start_time' => $r['mulai'],
                'end_time' => $r['selesai'],
                'duration_formatted' => $r['durasi'],
                'throughput_formatted' => $r['throughput'],
                'mode' => $r['items'][0]['mode'] ?? 'AUTOMATIC_STAND_ALONE',
                'operator' => $r['items'][0]['operator'] ?? 'CCS_BDS',
                'items' => $itemsColl,
                'subtotal_weight' => $cleanBatchTotal,
            ]);
        }

        $transferPalletRecords = collect($report2Data['rows'])->map(fn ($row) => (object) [
            'batch_id' => $row['noBatch'],
            'start_time' => $row['mulai'],
            'end_time' => $row['selesai'],
            'transport_id' => $row['transportId'],
            'pallet_id' => $row['palletId'],
            'item_code' => $row['item'],
            'transport_mode' => $row['mode'],
            'quantity' => (float) str_replace(',', '', $row['trayKantong']),
            'duration_formatted' => $row['durasi'],
            'throughput_formatted' => $row['throughput'],
        ]);

        // 2. Report 3 & 4
        $report3Data = $this->computeReport3($date);
        $report4Data = $this->computeReport4($date);

        // Mapping khusus Report 4: Robotic Arm Per Pallet.
        $roboticArmPalletRecords = collect($report4Data['rows'])->map(
            fn ($row) => (object) [
                'batch_id' => $row['noBatch'],
                'start_time' => $row['mulai'],
                'end_time' => $row['selesai'],
                'transport_id' => $row['transportId'],
                'pallet_id' => $row['palletId'],
                'item_code' => $row['item'],
                'transport_mode' => $row['mode'],
                'quantity' => (float) ($row['quantity'] ?? str_replace(',', '', $row['trayKantong'])),
                'duration_seconds' => (float) ($row['duration_seconds'] ?? 0),
                'throughput' => (float) ($row['throughput_value'] ?? 0),
                'duration_formatted' => $row['durasi'],
                'throughput_formatted' => $row['throughput'],
            ]
        );

        // Load denomination lookup from database.
        $denoLookup = DB::table('bds_denominations')
            ->get()
            ->keyBy(fn ($row) => trim((string) $row->code).'|'.trim((string) $row->deno_type))
            ->map(fn ($row) => [
                'Quantity' => $row->quantity,
                'DenoValue' => $row->value,
            ])
            ->all();

        // Load emission lookup from database.
        $emisLookup = DB::table('bds_emissions')
            ->get()
            ->keyBy(fn ($row) => trim((string) $row->code))
            ->map(fn ($row) => [
                'EmissionYear' => $row->year,
                'Year' => $row->year,
            ])
            ->all();

        // 3. Report 5, 6, 7, 8 (Pengambilan Data Dasar)
        $er2Raw = $this->queryRecordsForDate(EventRecord2::class, $date);
        $er3Raw = $this->queryRecordsForDate(EventRecord3::class, $date);

        $er2 = $this->dedupLatestByBatchTray($er2Raw);
        $er3 = $er3Raw->filter(fn ($r) => ! empty(trim((string) $this->getField($r, 'batch_number', 'BatchNumber'))));

        $er2TransportLookup = $this->buildEr2TransportLookup($er2);
        $er2TransportLookup2Key = $this->buildEr2TransportLookup2Key($er2);
        $er2TimestampLookup = $this->buildEr2TimestampLookup($er2);

        // Khusus Report 5 (Menggunakan fungsi lama khusus Automatic)
        $vwRows = $this->buildVwRoboticArmTray($er2, $er3);
        $report5Data = $this->computeReport5($vwRows, $er2TransportLookup, $er2TimestampLookup);

        $depalletizerTrayRecords = collect($report5Data['rows'] ?? [])->map(
            fn ($row) => (object) [
                'batch_id' => $row['noBatch'] ?? '',
                'pallet_id' => $row['palletId'] ?? '',
                'feeder_start_time' => $row['mulai'] ?? null,
                'feeder_end_time' => $row['selesai'] ?? null,
                'transport_id' => $row['transportId'] ?? '',
                'tray_id' => $row['trayId'] ?? '',
                'item_code' => $row['item'] ?? '',
                'transport_mode' => $row['mode'] ?? '',
                'weight_kg' => (float) ($row['weight_kg'] ?? 0),
                'duration_seconds' => (float) ($row['duration_seconds'] ?? 0),
                'throughput' => (float) ($row['throughput_value'] ?? 0),
            ]
        );

        $vwRowsUniversal = $this->buildVwRoboticArmTrayUniversal($er2, $er3);

        $report6Result = $this->computeReport6(
            $vwRowsUniversal,
            $er2TransportLookup2Key,
            $denoLookup
        );

        $minSelesaiByBatch = $report6Result['min_selesai_by_batch'] ?? [];
        $minSelesaiByBatchMode = $report6Result['min_selesai_by_batch_mode'] ?? [];

        $er4Raw = $this->queryRecordsForDate(EventRecord4::class, $date);

        $er4Events = $er4Raw
            ->map(function ($r) {
                return [
                    'ts' => $this->parseTs(
                        $this->getField($r, 'timestamp', 'Timestamp')
                    ),
                    'state' => strtoupper(trim((string) $this->getField(
                        $r,
                        'idle_state',
                        'IdleState'
                    ))),
                    'shredder' => strtoupper(trim((string) $this->getField(
                        $r,
                        'shredder',
                        'Shredder'
                    ))),
                    'event' => strtoupper(trim((string) $this->getField(
                        $r,
                        'shredder_event',
                        'ShredderEvent'
                    ))),
                ];
            })
            ->filter(fn ($e) => $e['ts'] instanceof Carbon)
            ->values()
            ->all();

        $report7Result = $this->computeReport7(
            $vwRowsUniversal,
            $er4Events,
            $minSelesaiByBatch,
            $minSelesaiByBatchMode
        );

        Log::info('Report 7 Manual Diagnostic', [
            'universal_total' => $vwRowsUniversal->count(),

            'universal_manual' => $vwRowsUniversal
                ->filter(fn ($r) => $this->isManualMode(
                    (string) $this->getField(
                        $r,
                        'transport_mode',
                        'TransportMode'
                    )
                ))
                ->count(),

            'report6_manual' => collect($report6Result['rows'] ?? [])
                ->filter(fn ($r) => $this->isManualMode(
                    (string) ($r['mode'] ?? '')
                ))
                ->count(),

            'report7_manual' => collect($report7Result['rows'] ?? [])
                ->filter(fn ($r) => $this->isManualMode(
                    (string) ($r['mode'] ?? '')
                ))
                ->count(),
        ]);

        $report8Certs = $this->computeReport8Certificates(
            $formattedDateDot,
            $vwRowsUniversal,
            $report7Result['raw_by_batch'],
            $denoLookup,
            $emisLookup
        );

        $supervisor = User::where('role', 'supervisor')->first();
        $teamLeader = User::where('is_team_leader', true)->first() ?? User::where('role', 'operator')->first();

        return [
            'date' => $date,
            'batchId' => $batchId,
            'supervisor' => $supervisor,
            'supervisorName' => $supervisor?->name ?? 'Pemimpin Pelaksana',
            'supervisorNip' => $supervisor?->nip ?? '-',
            'teamLeader' => $teamLeader,
            'teamLeaderName' => $teamLeader?->name ?? 'Pengawas',
            'teamLeaderNip' => $teamLeader?->nip ?? '-',
            'batches' => $batches,
            'batchItemGroups' => $batchItemGroups,
            'transferPalletRecords' => $transferPalletRecords,
            'roboticArmPalletRecords' => $roboticArmPalletRecords,
            'report3' => $report3Data,
            'report4' => $report4Data,
            'report5' => $report5Data,
            'report6' => $report6Result,
            'report7' => $report7Result['rows'],
            'report8Certificates' => $report8Certs,
            'formattedDateDot' => $formattedDateDot,
            'formattedDateSlash' => $formattedDateSlash,
            'depalletizerTrayRecords' => $depalletizerTrayRecords,
            'depalTrays' => $depalletizerTrayRecords,
        ];
    }
}
