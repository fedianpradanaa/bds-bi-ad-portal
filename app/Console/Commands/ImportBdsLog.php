<?php

namespace App\Console\Commands;

use App\Services\OperationLogImportException;
use App\Services\OperationLogImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('bds:import-operation-logs {path? : File atau folder .txt/.log/.log.N; default storage/app/operation-logs/incoming}')]
#[Description('Import file log teks BDS ke tabel operation_logs.')]
class ImportBdsLog extends Command
{
    public function handle(OperationLogImportService $importService): int
    {
        $path = $this->argument('path');
        if ($path === null) {
            $path = storage_path('app/operation-logs/incoming');
            File::ensureDirectoryExists($path);
        }

        if (File::isFile($path)) {
            $files = [$path];
        } elseif (File::isDirectory($path)) {
            $files = collect(File::allFiles($path))
                ->filter(fn ($file): bool => $this->isSupportedLogFile($file->getPathname()))
                ->map(fn ($file): string => $file->getPathname())
                ->values()
                ->all();
        } else {
            $this->error("Path tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $files = array_values(array_filter(
            $files,
            fn (string $file): bool => $this->isSupportedLogFile($file)
        ));

        if ($files === []) {
            if (! File::isDirectory($path)) {
                $this->error('File harus berekstensi .txt, .log, atau .log.N (contoh: .log.1).');

                return self::FAILURE;
            }

            $this->info("Tidak ada file .txt atau .log di {$path}.");

            return self::SUCCESS;
        }

        $totalInserted = 0;
        $totalSkipped = 0;

        foreach ($files as $file) {
            try {
                $result = $importService->import($file);
            } catch (OperationLogImportException $exception) {
                $this->error("Gagal memproses {$file}: {$exception->getMessage()}");

                return self::FAILURE;
            }

            $totalInserted += $result['inserted'];
            $totalSkipped += $result['skipped'];
            $this->info("{$file}: {$result['inserted']} log diimpor, {$result['skipped']} baris diabaikan.");
        }

        $this->info("Selesai: {$totalInserted} log diimpor, {$totalSkipped} baris diabaikan.");

        return self::SUCCESS;
    }

    private function isSupportedLogFile(string $path): bool
    {
        return preg_match('/\.(?:txt|log)(?:\.\d+)?$/i', basename($path)) === 1;
    }
}
