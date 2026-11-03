<?php

namespace App\Services;

use App\Models\OperationLog;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OperationLogXlsxExporter
{
    /**
     * @param  iterable<OperationLog>  $logs
     * @param  array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}  $filters
     */
    public function download(
        iterable $logs,
        array $filters,
        string $reportTitle = 'BDS - OPERATION LOG',
        string $filenamePrefix = 'BDS-Operation-Log',
        string $sheetName = 'Operation Log',
        array $additionalColumns = []
    ): BinaryFileResponse {
        $xlsxPath = tempnam(sys_get_temp_dir(), 'bds-operation-logs-');
        $worksheetPath = tempnam(sys_get_temp_dir(), 'bds-operation-logs-sheet-');

        if ($xlsxPath === false || $worksheetPath === false) {
            if (is_string($xlsxPath)) {
                unlink($xlsxPath);
            }
            if (is_string($worksheetPath)) {
                unlink($worksheetPath);
            }

            throw new RuntimeException('Unable to create temporary XLSX files.');
        }

        try {
            $this->writeWorksheet($worksheetPath, $logs, $filters, $reportTitle, $additionalColumns);
            $this->writeZipArchive($xlsxPath, [
                '[Content_Types].xml' => $this->contentTypesXml(),
                '_rels/.rels' => $this->rootRelationshipsXml(),
                'xl/workbook.xml' => $this->workbookXml($sheetName),
                'xl/_rels/workbook.xml.rels' => $this->workbookRelationshipsXml(),
                'xl/worksheets/sheet1.xml' => ['path' => $worksheetPath],
            ]);
        } catch (\Throwable $exception) {
            unlink($xlsxPath);

            throw $exception;
        } finally {
            unlink($worksheetPath);
        }

        $filename = $filenamePrefix.'-'.now('Asia/Jakarta')->format('Ymd-His').'.xlsx';

        return response()
            ->download($xlsxPath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  iterable<OperationLog>  $logs
     * @param  array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}  $filters
     */
    private function writeWorksheet(
        string $path,
        iterable $logs,
        array $filters,
        string $reportTitle,
        array $additionalColumns
    ): void {
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the temporary XLSX worksheet.');
        }

        $startDate = $filters['start_date'] ?? 'Beginning';
        $endDate = $filters['end_date'] ?? 'Latest';
        $period = empty($filters['start_date']) && empty($filters['end_date'])
            ? 'All dates'
            : $startDate.' to '.$endDate;
        $rows = [
            [$reportTitle],
            ['Period: '.$period],
            ['Log level: '.($filters['level'] ?? 'All'), 'Search: '.($filters['q'] ?? '')],
            array_merge(['No', 'Timestamp', 'Level'], array_values($additionalColumns), ['Message details']),
        ];

        try {
            $this->writeAll(
                $stream,
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                    .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                    .'<sheetData>'
            );

            foreach ($rows as $index => $row) {
                $this->writeRow($stream, $index + 1, $row);
            }

            $rowNumber = count($rows) + 1;
            foreach ($logs as $log) {
                if ($rowNumber > 1_048_576) {
                    throw new RuntimeException('The filtered operation logs exceed Excel worksheet row limits.');
                }

                $values = [
                    (string) ($rowNumber - count($rows)),
                    $log->timestamp->format('Y-m-d H:i:s.v'),
                    $log->log_level,
                ];

                foreach (array_keys($additionalColumns) as $attribute) {
                    $values[] = (string) ($log->getAttribute($attribute) ?? '');
                }

                $values[] = $log->message_detail;

                $this->writeRow($stream, $rowNumber, $values);
                $rowNumber++;
            }

            $this->writeAll($stream, '</sheetData></worksheet>');
        } catch (\Throwable $exception) {
            fclose($stream);

            throw $exception;
        }

        if (! fclose($stream)) {
            throw new RuntimeException('Unable to finalize the XLSX worksheet.');
        }
    }

    /**
     * @param  resource  $stream
     * @param  array<int, string>  $values
     */
    private function writeRow($stream, int $rowNumber, array $values): void
    {
        $cells = [];
        foreach ($values as $columnIndex => $value) {
            $cellReference = $this->columnName($columnIndex + 1).$rowNumber;
            $safeValue = htmlspecialchars(
                mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '', 0, 32767),
                ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8',
            );

            $cells[] = '<c r="'.$cellReference.'" t="inlineStr"><is><t xml:space="preserve">'
                .$safeValue
                .'</t></is></c>';
        }

        $this->writeAll($stream, '<row r="'.$rowNumber.'">'.implode('', $cells).'</row>');
    }

    private function columnName(int $column): string
    {
        $name = '';
        while ($column > 0) {
            $column--;
            $name = chr(65 + ($column % 26)).$name;
            $column = intdiv($column, 26);
        }

        return $name;
    }

    /**
     * Write an uncompressed ZIP package using core PHP functions only.
     *
     * @param  array<string, string|array{path: string}>  $files
     */
    private function writeZipArchive(string $path, array $files): void
    {
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the temporary XLSX file.');
        }

        $centralDirectory = '';
        $offset = 0;
        $timestamp = getdate();
        $dosTime = ($timestamp['hours'] << 11)
            | ($timestamp['minutes'] << 5)
            | intdiv($timestamp['seconds'], 2);
        $dosDate = (($timestamp['year'] - 1980) << 9)
            | ($timestamp['mon'] << 5)
            | $timestamp['mday'];

        try {
            foreach ($files as $name => $source) {
                $isFile = is_array($source);
                $contentsLength = $isFile ? filesize($source['path']) : strlen($source);
                $checksum = $isFile ? hash_file('crc32b', $source['path']) : hash('crc32b', $source);
                if ($contentsLength === false || $contentsLength > 0xFFFFFFFF || $checksum === false) {
                    throw new RuntimeException('The XLSX worksheet exceeds the supported ZIP size.');
                }

                $checksumValue = (int) hexdec($checksum);
                $nameLength = strlen($name);
                $localHeader = pack(
                    'VvvvvvVVVvv',
                    0x04034B50,
                    20,
                    0,
                    0,
                    $dosTime,
                    $dosDate,
                    $checksumValue,
                    $contentsLength,
                    $contentsLength,
                    $nameLength,
                    0,
                );
                $this->writeAll($stream, $localHeader.$name);

                if ($isFile) {
                    $this->copyFileContents($stream, $source['path']);
                } else {
                    $this->writeAll($stream, $source);
                }

                $centralDirectory .= pack(
                    'VvvvvvvVVVvvvvvVV',
                    0x02014B50,
                    20,
                    20,
                    0,
                    0,
                    $dosTime,
                    $dosDate,
                    $checksumValue,
                    $contentsLength,
                    $contentsLength,
                    $nameLength,
                    0,
                    0,
                    0,
                    0,
                    0,
                    $offset,
                ).$name;

                $offset += strlen($localHeader) + $nameLength + $contentsLength;
            }

            $centralDirectoryOffset = $offset;
            $this->writeAll($stream, $centralDirectory);
            $this->writeAll($stream, pack(
                'VvvvvVVv',
                0x06054B50,
                0,
                0,
                count($files),
                count($files),
                strlen($centralDirectory),
                $centralDirectoryOffset,
                0,
            ));
        } catch (\Throwable $exception) {
            fclose($stream);

            throw new RuntimeException('Unable to write the XLSX ZIP package.', previous: $exception);
        }

        if (! fclose($stream)) {
            throw new RuntimeException('Unable to finalize the XLSX file.');
        }
    }

    /**
     * @param  resource  $stream
     */
    private function copyFileContents($stream, string $path): void
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Unable to read the temporary XLSX worksheet.');
        }

        try {
            while (! feof($file)) {
                $chunk = fread($file, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read the temporary XLSX worksheet.');
                }
                if ($chunk !== '') {
                    $this->writeAll($stream, $chunk);
                }
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @param  resource  $stream
     */
    private function writeAll($stream, string $contents): void
    {
        $length = strlen($contents);
        $written = 0;

        while ($written < $length) {
            $bytes = fwrite($stream, substr($contents, $written));
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('Unable to write XLSX data to the temporary file.');
            }
            $written += $bytes;
        }
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';
    }

    private function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(string $reportTitle): string
    {
        $sheetName = htmlspecialchars(mb_substr($reportTitle, 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$sheetName.'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function workbookRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';
    }
}
