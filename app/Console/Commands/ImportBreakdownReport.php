<?php

namespace App\Console\Commands;

use App\Models\BdsProcessedFile;
use App\Models\BreakdownReport;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ImportBreakdownReport extends Command
{
    protected $signature = 'report:import-breakdown';

    protected $description = 'Import EAG Breakdown CSV reports for the last 2 days based on filename date with detailed custom logging.';

    // Helper untuk menulis ke log khusus breakdown
    private function logInfo(string $message, array $context = []): void
    {
        $this->info($message);
        try {
            Log::channel('breakdown')->info($message, $context);
        } catch (Throwable $e) {
            Log::info($message, $context); // Fallback ke log default jika channel belum diset
        }
    }

    private function logError(string $message, array $context = []): void
    {
        $this->error($message);
        try {
            Log::channel('breakdown')->error($message, $context);
        } catch (Throwable $e) {
            Log::error($message, $context);
        }
    }

    public function handle(): int
    {
        $this->logInfo('=== START: Breakdown Report Import Job Started ===');

        $sourcePath = env(
            'MHS_BREAKDOWN_SOURCE_PATH',
            (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'
                ? 'D:/GD/ad-portal/mhs-reports/BreakDown'
                : base_path('mhs-reports/BreakDown')
            )
        );

        $storageDestPath = storage_path('app/mhs-reports/BreakDown');

        $this->logInfo("Checking source directory: {$sourcePath}");

        if (! File::exists($sourcePath)) {
            $this->logError("CRITICAL: Source directory not found: {$sourcePath}");

            return self::FAILURE;
        }

        $files = File::allFiles($sourcePath);
        $totalFiles = count($files);
        $this->logInfo("Found total {$totalFiles} files in source directory.");

        $processedCount = 0;
        $updatedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        $allowedDates = [
            Carbon::now()->format('Y-m-d'),
            Carbon::now()->subDay()->format('Y-m-d'),
        ];

        $this->logInfo('DEBUG Current Date: '.Carbon::now()->format('Y-m-d H:i:s'));
        $this->logInfo('DEBUG Allowed Dates: '.json_encode($allowedDates));

        $this->logInfo('Allowed dates filter for import: '.implode(', ', $allowedDates));

        foreach ($files as $file) {
            if (strtolower($file->getExtension()) !== 'csv') {
                continue;
            }

            $filePath = $file->getRealPath();
            $fileName = $file->getFilename();
            $fileMtime = $file->getMTime();
            $relativePath = str_replace('\\', '/', $file->getRelativePathname());

            try {
                // Cek ekstrak tanggal
                try {
                    $fileDate = $this->extractReportDate($fileName);
                } catch (Throwable $e) {
                    $this->logError("Skipping file due to filename format error: {$fileName} - ".$e->getMessage());

                    continue;
                }

                // Cek filter tanggal
                if (! in_array($fileDate, $allowedDates)) {
                    $this->logInfo("Skipping {$fileName}: Extracted date [{$fileDate}] is not within allowed dates.");

                    continue;
                }

                $this->logInfo("Processing file: {$fileName} (Date: {$fileDate})");

                $rowsCount = count(file($filePath));

                $loggedFile = BdsProcessedFile::where('report_type', 'breakdown')
                    ->where('file_path', $relativePath)
                    ->first();

                $isNew = false;
                $isChanged = false;

                if (! $loggedFile) {
                    $isNew = true;
                } else {
                    $loggedMtimeTimestamp = $loggedFile->file_mtime ? Carbon::parse($loggedFile->file_mtime)->timestamp : 0;

                    if ($fileMtime !== $loggedMtimeTimestamp || (int) $loggedFile->rows_count !== $rowsCount) {
                        $isChanged = true;
                    }
                }

                $destinationPath = $storageDestPath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
                $destinationDirectory = dirname($destinationPath);

                if (! $isNew && ! $isChanged) {
                    if (! File::exists($destinationPath)) {
                        if (! File::exists($destinationDirectory)) {
                            File::makeDirectory($destinationDirectory, 0755, true);
                        }
                        File::copy($filePath, $destinationPath);
                    }
                    $this->logInfo("Skipped (No changes): {$relativePath}");
                    $skippedCount++;

                    continue;
                }

                $rows = $this->readCsv($filePath);
                $records = [];

                foreach ($rows as $row) {
                    $records[] = [
                        'date' => $fileDate,
                        'unique_id' => $row['UniqueId'],
                        'event_start' => $this->parseDateTime($row['EventStart']),
                        'event_unit' => $row['EventUnit'] ?: null,
                        'event_number' => $row['EventNumber'] ?: null,
                        'event_stop' => $this->parseDateTime($row['EventStop']),
                        'duration' => $row['Duration'] ?: null,
                        'eng_description' => $row['EngDescription'] ?: null,
                        'ind_description' => $row['IndDescription'] ?: null,
                        'source_file' => $relativePath,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                DB::transaction(function () use ($records) {
                    // Tidak perlu delete() manual lagi.
                    // Upsert akan otomatis meng-update baris yang sudah ada berdasarkan unique key,
                    // dan memasukkan baris baru (termasuk baris yang bertambah seiring berjalannya hari).

                    foreach (array_chunk($records, 500) as $chunk) {
                        BreakdownReport::upsert(
                            $chunk,
                            ['source_file', 'unique_id'], // Kunci unik gabungan
                            [
                                'date',
                                'event_start',
                                'event_unit',
                                'event_number',
                                'event_stop',
                                'duration',
                                'eng_description',
                                'ind_description',
                                'updated_at',
                            ] // Kolom yang akan diperbarui jika ada baris dengan unique_id yang sama
                        );
                    }
                });

                if (! File::exists($destinationDirectory)) {
                    File::makeDirectory($destinationDirectory, 0755, true);
                }
                File::copy($filePath, $destinationPath);

                BdsProcessedFile::updateOrCreate(
                    [
                        'report_type' => 'breakdown',
                        'file_path' => $relativePath,
                    ],
                    [
                        'file_hash' => hash_file('sha256', $filePath),
                        'rows_count' => $rowsCount,
                        'file_mtime' => Carbon::createFromTimestamp($fileMtime),
                    ]
                );

                if ($isNew) {
                    $this->logInfo("SUCCESS Imported: {$relativePath} (".count($records).' events)');
                    $processedCount++;
                } else {
                    $this->logInfo("SUCCESS Updated: {$relativePath} (File changed)");
                    $updatedCount++;
                }
            } catch (Throwable $e) {
                $failedCount++;
                $errorMsg = "FAILED processing file {$relativePath}: ".$e->getMessage();
                $this->logError($errorMsg, ['exception' => $e]);
            }
        }

        $doneMsg = "=== FINISHED: New: {$processedCount}, Updated: {$updatedCount}, Skipped: {$skippedCount}, Failed: {$failedCount} ===";
        $this->logInfo($doneMsg);

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function extractReportDate(string $filename): string
    {
        if (! preg_match('/^BD_Report_(\d{4}-\d{2}-\d{2})/', $filename, $matches)) {
            throw new RuntimeException("Invalid Breakdown filename format: {$filename}");
        }

        $date = Carbon::createFromFormat('!Y-m-d', $matches[1]);

        if (! $date || $date->format('Y-m-d') !== $matches[1]) {
            throw new RuntimeException("Invalid report date parsed in filename: {$filename}");
        }

        return $date->format('Y-m-d');
    }

    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot open CSV file: {$path}");
        }

        try {
            $header = fgetcsv($handle, 0, ',', '"', '\\');

            if ($header === false || $header === [null]) {
                throw new RuntimeException('CSV is empty or has no header.');
            }

            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            $header = array_map(fn ($value) => trim((string) $value), $header);

            $required = [
                'UniqueId', 'EventStart', 'EventUnit', 'EventNumber',
                'EventStop', 'Duration', 'EngDescription', 'IndDescription',
            ];

            if (array_diff($required, $header)) {
                throw new RuntimeException('CSV header does not match expected EAG format.');
            }

            $rows = [];

            while (($values = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if ($values === [null]) {
                    continue;
                }

                if (count($values) !== count($header)) {
                    throw new RuntimeException('CSV row column count mismatch.');
                }

                $row = array_combine($header, $values);

                if (trim((string) ($row['UniqueId'] ?? '')) === '') {
                    throw new RuntimeException('CSV contains an event without UniqueId.');
                }

                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function parseDateTime(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            throw new RuntimeException("Invalid event date/time value: {$value}", 0, $e);
        }
    }
}
