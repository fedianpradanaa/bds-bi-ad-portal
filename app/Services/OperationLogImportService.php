<?php

namespace App\Services;

use App\Models\OperationLog;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use SplFileObject;

class OperationLogImportService
{
    private const LOG_HEADER_PATTERN = '/^(?<timestamp>\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2},\d{3}) \[(?<thread>[^\]]+)\]\s+(?<level>[A-Za-z]+)\s+(?<message>.*)$/';

    private const LOG_LEVELS = ['DEBUG', 'INFO', 'WARN', 'ERROR', 'FATAL'];

    /**
     * @return array{inserted: int, skipped: int}
     */
    public function import(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new OperationLogImportException("File log tidak ditemukan atau tidak dapat dibaca: {$path}");
        }

        $file = new SplFileObject($path, 'r');
        $inserted = 0;
        $skipped = 0;
        $lineNumber = 0;
        $currentRecord = null;
        $batch = [];

        DB::transaction(function () use (
            $file,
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
                        $this->appendRecord($currentRecord, $batch, $inserted);
                    }

                    $currentRecord = $this->parseHeader($matches, $lineNumber);

                    continue;
                }

                if ($currentRecord !== null) {
                    $currentRecord['message_detail'] .= "\n".$line;
                } elseif (trim($line) !== '') {
                    $skipped++;
                }
            }

            if ($currentRecord !== null) {
                $this->appendRecord($currentRecord, $batch, $inserted);
            }

            if ($batch !== []) {
                OperationLog::query()->insert($batch);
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
    private function parseHeader(array $matches, int $lineNumber): array
    {
        try {
            $timestamp = Carbon::createFromFormat(
                'Y-m-d H:i:s,v',
                $matches['timestamp'],
                config('app.timezone')
            );
        } catch (InvalidFormatException $exception) {
            throw new OperationLogImportException(
                "Timestamp tidak valid pada baris {$lineNumber}: {$matches['timestamp']}",
                previous: $exception
            );
        }

        if ($timestamp->format('Y-m-d H:i:s,v') !== $matches['timestamp']) {
            throw new OperationLogImportException(
                "Timestamp tidak valid pada baris {$lineNumber}: {$matches['timestamp']}"
            );
        }

        $logLevel = strtoupper($matches['level']);
        if (! in_array($logLevel, self::LOG_LEVELS, true)) {
            throw new OperationLogImportException(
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
            throw new OperationLogImportException(
                "Thread source atau component kosong pada baris {$lineNumber}."
            );
        }

        if (mb_strlen($threadSource) > 255 || mb_strlen($component) > 255) {
            throw new OperationLogImportException(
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
     * @param  array<int, array<string, string>>  $batch
     */
    private function appendRecord(array $record, array &$batch, int &$inserted): void
    {
        $now = now()->format('Y-m-d H:i:s.v');

        $batch[] = [
            'timestamp' => $record['timestamp']->format('Y-m-d H:i:s.v'),
            'thread_source' => $record['thread_source'],
            'log_level' => $record['log_level'],
            'component_modul' => $record['component_modul'],
            'message_detail' => $record['message_detail'],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (count($batch) >= 500) {
            OperationLog::query()->insert($batch);
            $inserted += count($batch);
            $batch = [];
        }
    }
}
