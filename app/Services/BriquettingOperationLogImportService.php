<?php

namespace App\Services;

use App\Models\BriquettingOperationLog;
use App\Models\BriquettingOperationLogMaster;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use SplFileObject;
use ValueError;

class BriquettingOperationLogImportService
{
    private const CSV_HEADER = [
        'timestamp',
        'thread_source',
        'log_level',
        'component_modul',
        'message_detail',
    ];

    private const LOG_LEVELS = ['DEBUG', 'INFO', 'WARN', 'ERROR', 'FATAL'];

    private const MAPPING_VALUE_PATTERN = '/Data Changed:\s*<[^>]+>\s*=\s*<(?<value>\d+)>/i';

    private const LOG_HEADER_PATTERN = '/^(?<timestamp>\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2},\d{3}) \[(?<thread>[^\]]+)\]\s+(?<level>[A-Za-z]+)\s+(?<message>.*)$/';

    /**
     * @return array{inserted: int, skipped: int}
     */
    public function import(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new BriquettingOperationLogImportException(
                "File CSV tidak ditemukan atau tidak dapat dibaca: {$path}"
            );
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new BriquettingOperationLogImportException("File CSV tidak dapat dibuka: {$path}");
        }

        $inserted = 0;
        $skipped = 0;

        try {
            $header = fgetcsv($handle, 0, ',', '"', '');

            if ($header === false || $header === [null]) {
                throw new BriquettingOperationLogImportException('CSV kosong atau tidak memiliki header.');
            }

            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
            $header = array_map(
                static fn (mixed $value): string => strtolower(trim((string) $value)),
                $header
            );

            if ($header !== self::CSV_HEADER) {
                throw new BriquettingOperationLogImportException(
                    'Header CSV harus berurutan: timestamp,thread_source,log_level,component_modul,message_detail.'
                );
            }

            $masters = BriquettingOperationLogMaster::query()
                ->get(['id', 'mapping_value'])
                ->keyBy('mapping_value');

            DB::transaction(function () use ($handle, $masters, &$inserted, &$skipped): void {
                $rowNumber = 1;
                $batch = [];

                while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    $rowNumber++;

                    if ($values === [null] || $values === array_fill(0, count(self::CSV_HEADER), '')) {
                        $skipped++;

                        continue;
                    }

                    if (count($values) !== count(self::CSV_HEADER)) {
                        throw new BriquettingOperationLogImportException(
                            "Jumlah kolom CSV tidak sesuai pada baris {$rowNumber}."
                        );
                    }

                    $timestamp = $this->parseTimestamp(trim((string) $values[0]), $rowNumber);
                    $threadSource = trim((string) $values[1]);
                    $logLevel = strtoupper(trim((string) $values[2]));
                    $component = trim((string) $values[3]);
                    $message = trim((string) $values[4]);

                    if ($threadSource === '' || $component === '' || $message === '') {
                        throw new BriquettingOperationLogImportException(
                            "Thread/source, component, dan message wajib diisi pada baris {$rowNumber}."
                        );
                    }

                    if (mb_strlen($threadSource) > 255 || mb_strlen($component) > 255) {
                        throw new BriquettingOperationLogImportException(
                            "Thread/source atau component melebihi 255 karakter pada baris {$rowNumber}."
                        );
                    }

                    if (! in_array($logLevel, self::LOG_LEVELS, true)) {
                        throw new BriquettingOperationLogImportException(
                            "Level log tidak dikenal pada baris {$rowNumber}: {$logLevel}"
                        );
                    }

                    if (preg_match(self::MAPPING_VALUE_PATTERN, $message, $mappingMatch) !== 1) {
                        $skipped++;

                        continue;
                    }

                    $master = $masters->get($mappingMatch['value']);
                    if ($master === null) {
                        $skipped++;

                        continue;
                    }

                    $now = now()->format('Y-m-d H:i:s');
                    $batch[] = [
                        'timestamp' => $timestamp->format('Y-m-d H:i:s.v'),
                        'thread_source' => $threadSource,
                        'log_level' => $logLevel,
                        'component_modul' => $component,
                        'message_detail' => $message,
                        'master_id' => $master->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (count($batch) === 500) {
                        BriquettingOperationLog::query()->insert($batch);
                        $inserted += count($batch);
                        $batch = [];
                    }
                }

                if ($batch !== []) {
                    BriquettingOperationLog::query()->insert($batch);
                    $inserted += count($batch);
                }
            });
        } finally {
            fclose($handle);
        }

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return array{inserted: int, skipped: int}
     */
    public function importLog(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new BriquettingOperationLogImportException(
                "File log tidak ditemukan atau tidak dapat dibaca: {$path}"
            );
        }

        $file = new SplFileObject($path, 'r');
        $masters = BriquettingOperationLogMaster::query()
            ->get(['id', 'mapping_value'])
            ->keyBy('mapping_value');
        $inserted = 0;
        $skipped = 0;
        $lineNumber = 0;
        $currentRecord = null;
        $batch = [];

        DB::transaction(function () use (
            $file,
            $masters,
            &$inserted,
            &$skipped,
            &$lineNumber,
            &$currentRecord,
            &$batch
        ): void {
            foreach ($file as $line) {
                $lineNumber++;
                $line = rtrim($line, "\r\n");
                if ($lineNumber === 1) {
                    $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
                }

                if (preg_match(self::LOG_HEADER_PATTERN, $line, $matches) === 1) {
                    if ($currentRecord !== null) {
                        $this->appendLogRecord($currentRecord, $masters, $batch, $inserted, $skipped);
                    }

                    $currentRecord = $this->parseLogHeader($matches, $lineNumber);

                    continue;
                }

                if ($currentRecord !== null) {
                    $currentRecord['message_detail'] .= "\n".$line;
                } elseif (trim($line) !== '') {
                    $skipped++;
                }
            }

            if ($currentRecord !== null) {
                $this->appendLogRecord($currentRecord, $masters, $batch, $inserted, $skipped);
            }

            if ($batch !== []) {
                BriquettingOperationLog::query()->insert($batch);
                $inserted += count($batch);
            }
        });

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  array<string, string>  $matches
     * @return array{timestamp: Carbon, thread_source: string, log_level: string, component_modul: string, message_detail: string}
     */
    private function parseLogHeader(array $matches, int $lineNumber): array
    {
        try {
            $timestamp = Carbon::createFromFormat(
                'Y-m-d H:i:s,v',
                $matches['timestamp'],
                config('app.timezone')
            );
        } catch (InvalidFormatException|ValueError $exception) {
            throw new BriquettingOperationLogImportException(
                "Timestamp tidak valid pada baris {$lineNumber}: {$matches['timestamp']}",
                previous: $exception
            );
        }

        if ($timestamp === false || $timestamp->format('Y-m-d H:i:s,v') !== $matches['timestamp']) {
            throw new BriquettingOperationLogImportException(
                "Timestamp tidak valid pada baris {$lineNumber}: {$matches['timestamp']}"
            );
        }

        $logLevel = strtoupper($matches['level']);
        if (! in_array($logLevel, self::LOG_LEVELS, true)) {
            throw new BriquettingOperationLogImportException(
                "Level log tidak dikenal pada baris {$lineNumber}: {$matches['level']}"
            );
        }

        $message = $matches['message'];
        if (preg_match('/^(?<component>.*?)\s+@\s+.*$/', $message, $parts) === 1) {
            $component = trim($parts['component']);
        } else {
            $component = 'Unknown';
        }

        $threadSource = trim($matches['thread']);
        if ($threadSource === '' || $component === '') {
            throw new BriquettingOperationLogImportException(
                "Thread source atau component kosong pada baris {$lineNumber}."
            );
        }

        if (mb_strlen($threadSource) > 255 || mb_strlen($component) > 255) {
            throw new BriquettingOperationLogImportException(
                "Thread source atau component melebihi 255 karakter pada baris {$lineNumber}."
            );
        }

        return [
            'timestamp' => $timestamp,
            'thread_source' => $threadSource,
            'log_level' => $logLevel,
            'component_modul' => $component,
            'message_detail' => $message,
        ];
    }

    /**
     * @param  array{timestamp: Carbon, thread_source: string, log_level: string, component_modul: string, message_detail: string}  $record
     * @param  Collection<int|string, BriquettingOperationLogMaster>  $masters
     * @param  array<int, array<string, mixed>>  $batch
     */
    private function appendLogRecord(
        array $record,
        Collection $masters,
        array &$batch,
        int &$inserted,
        int &$skipped
    ): void {
        if (preg_match(self::MAPPING_VALUE_PATTERN, $record['message_detail'], $mappingMatch) !== 1) {
            $skipped++;

            return;
        }

        $master = $masters->get($mappingMatch['value']);
        if ($master === null) {
            $skipped++;

            return;
        }

        $now = now()->format('Y-m-d H:i:s');
        $batch[] = [
            'timestamp' => $record['timestamp']->format('Y-m-d H:i:s.v'),
            'thread_source' => $record['thread_source'],
            'log_level' => $record['log_level'],
            'component_modul' => $record['component_modul'],
            'message_detail' => $record['message_detail'],
            'master_id' => $master->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (count($batch) === 500) {
            BriquettingOperationLog::query()->insert($batch);
            $inserted += count($batch);
            $batch = [];
        }
    }

    /**
     * @throws BriquettingOperationLogImportException
     */
    private function parseTimestamp(string $value, int $rowNumber): Carbon
    {
        foreach (['Y-m-d H:i:s.v', 'Y-m-d H:i:s,v', 'Y-m-d H:i:s'] as $format) {
            try {
                $timestamp = Carbon::createFromFormat($format, $value, config('app.timezone'));
            } catch (InvalidFormatException|ValueError) {
                continue;
            }

            if ($timestamp !== false && $timestamp->format($format) === $value) {
                return $timestamp;
            }
        }

        throw new BriquettingOperationLogImportException(
            "Timestamp tidak valid pada baris {$rowNumber}: {$value}"
        );
    }
}
