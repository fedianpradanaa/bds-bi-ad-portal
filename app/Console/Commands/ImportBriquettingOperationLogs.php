<?php

namespace App\Console\Commands;

use App\Services\BriquettingOperationLogImportException;
use App\Services\BriquettingOperationLogImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('bds:import-briquetting-operation-logs {path? : CSV/log file or folder; default storage/app/briquetting-operation-logs/incoming}')]
#[Description('Import Briquetting operation log CSV or text log files into briquetting_operation_logs.')]
class ImportBriquettingOperationLogs extends Command
{
    public function handle(BriquettingOperationLogImportService $importService): int
    {
        $path = $this->argument('path');
        if ($path === null) {
            $path = storage_path('app/briquetting-operation-logs/incoming');
            File::ensureDirectoryExists($path);
        }

        if (File::isFile($path)) {
            $files = [$path];
        } elseif (File::isDirectory($path)) {
            $files = collect(File::allFiles($path))
                ->filter(fn ($file): bool => $this->isSupportedFile($file->getPathname()))
                ->map(fn ($file): string => $file->getPathname())
                ->values()
                ->all();
        } else {
            $this->error("Path tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $files = array_values(array_filter(
            $files,
            fn (string $file): bool => $this->isSupportedFile($file)
        ));

        if ($files === []) {
            if (! File::isDirectory($path)) {
                $this->error('File harus berekstensi .csv atau .log.');

                return self::FAILURE;
            }

            $this->info("Tidak ada file CSV atau .log di {$path}.");

            return self::SUCCESS;
        }

        $totalInserted = 0;
        $totalSkipped = 0;

        foreach ($files as $file) {
            try {
                $result = strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'csv'
                    ? $importService->import($file)
                    : $importService->importLog($file);
            } catch (BriquettingOperationLogImportException $exception) {
                $this->error("Gagal memproses {$file}: {$exception->getMessage()}");

                return self::FAILURE;
            }

            $totalInserted += $result['inserted'];
            $totalSkipped += $result['skipped'];
            $this->info("{$file}: {$result['inserted']} log diimpor, {$result['skipped']} entri dilewati.");
        }

        $this->info("Selesai: {$totalInserted} log diimpor, {$totalSkipped} entri dilewati.");

        return self::SUCCESS;
    }

    private function isSupportedFile(string $path): bool
    {
        return preg_match('/\.(?:csv|log)$/i', basename($path)) === 1;
    }
}
