<?php

namespace App\Services\Bds;

use Illuminate\Support\Collection;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BreakdownReportXlsxExporter
{
    public function __construct(
        private readonly BreakdownReportService $reportService,
    ) {}

    public function download(
        Collection $reports,
        string $language,
        ?string $startDate,
        ?string $endDate,
    ): BinaryFileResponse {
        $language = in_array($language, ['id', 'en'], true) ? $language : 'id';
        $isIndonesian = $language === 'id';
        $filePath = tempnam(sys_get_temp_dir(), 'bds-breakdown-');

        if ($filePath === false) {
            throw new RuntimeException('Unable to create a temporary XLSX file.');
        }

        $rows = [
            [
                $isIndonesian ? 'Laporan Breakdown' : 'Breakdown Report',
                '',
                '',
                '',
                '',
                '',
                '',
            ],
            [
                ($isIndonesian ? 'Periode: ' : 'Period: ')
                    . ($startDate ?? '-')
                    . ($isIndonesian ? ' s.d. ' : ' to ')
                    . ($endDate ?? '-'),
                '',
                '',
                '',
                '',
                '',
                '',
            ],
            ['', '', '', '', '', '', ''],
            [
                'No',
                $isIndonesian ? 'Tanggal' : 'Date',
                $isIndonesian ? 'Waktu Breakdown' : 'Time of Breakdown',
                $isIndonesian ? 'Durasi' : 'Duration',
                $isIndonesian ? 'Unit' : 'Unit',
                $isIndonesian ? 'Detail Breakdown' : 'Breakdown Details',
                $isIndonesian ? 'Tindak Lanjut' : 'Follow-Up',
            ],
        ];

        $unitNames = $isIndonesian
            ? [
                1 => 'Unit Transfer',
                2 => 'Palletisasi & Depalletisasi',
                3 => 'Unit Feeder',
                4 => 'Unit Shredder',
                5 => 'Sistem Briquetting',
            ]
            : [
                1 => 'Transfer Unit',
                2 => 'Palletization & De-palletization',
                3 => 'Feeder Unit',
                4 => 'Shredder Unit',
                5 => 'Briquetting System',
            ];

        foreach ($reports->values() as $index => $report) {
            $description = $isIndonesian
                ? ($report->ind_description ?? $report->eng_description ?? '')
                : ($report->eng_description ?? $report->ind_description ?? '');
            $parsed = $this->reportService->parseDescription((string) $description, $language);
            $unitName = $unitNames[$report->applicable_unit] ?? (
                $report->assembly_group ?? ($isIndonesian ? 'Sistem Umum' : 'General System')
            );
            $eventLabel = $isIndonesian ? 'Peristiwa' : 'Event';

            $rows[] = [
                (string) ($index + 1),
                (string) ($report->date ?? ''),
                $report->event_start ? date('H:i:s', strtotime($report->event_start)) : '-',
                (string) ($report->duration ?? ''),
                $unitName . ' (' . $eventLabel . ': ' . ($report->event_number ?? '-') . ')',
                (string) ($parsed['details'] ?? '-'),
                (string) ($parsed['follow_up'] ?? '-'),
            ];
        }

        $files = [
            '[Content_Types].xml' => $this->contentTypesXml(),
            '_rels/.rels' => $this->rootRelationshipsXml(),
            'xl/workbook.xml' => $this->workbookXml(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelationshipsXml(),
            'xl/worksheets/sheet1.xml' => $this->worksheetXml($rows),
        ];

        try {
            $this->writeZipArchive($filePath, $files);
        } catch (RuntimeException $exception) {
            unlink($filePath);

            throw $exception;
        }

        $safeStartDate = preg_replace('/[^0-9-]/', '', $startDate ?? 'all') ?: 'all';
        $safeEndDate = preg_replace('/[^0-9-]/', '', $endDate ?? 'all') ?: 'all';
        $filename = sprintf(
            'Breakdown-Report-%s-%s-%s.xlsx',
            $safeStartDate,
            $safeEndDate,
            $language,
        );

        return response()
            ->download($filePath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * Write an uncompressed ZIP package using core PHP functions only.
     *
     * @param  array<string, string>  $files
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
            foreach ($files as $name => $contents) {
                $nameLength = strlen($name);
                $contentsLength = strlen($contents);
                $checksum = crc32($contents);
                $localHeader = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, $dosTime, $dosDate, $checksum, $contentsLength, $contentsLength, $nameLength, 0);

                $this->writeAll($stream, $localHeader . $name . $contents);

                $centralDirectory .= pack(
                    'VvvvvvvVVVvvvvvVV',
                    0x02014b50,
                    20,
                    20,
                    0,
                    0,
                    $dosTime,
                    $dosDate,
                    $checksum,
                    $contentsLength,
                    $contentsLength,
                    $nameLength,
                    0,
                    0,
                    0,
                    0,
                    0,
                    $offset,
                ) . $name;

                $offset += strlen($localHeader) + $nameLength + $contentsLength;
            }

            $centralDirectoryOffset = $offset;
            $this->writeAll($stream, $centralDirectory);
            $this->writeAll($stream, pack(
                'VvvvvVVv',
                0x06054b50,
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

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    private function worksheetXml(array $rows): string
    {
        $xmlRows = [];

        foreach ($rows as $rowIndex => $cells) {
            $cellXml = [];

            foreach ($cells as $columnIndex => $value) {
                $cellReference = chr(65 + $columnIndex) . ($rowIndex + 1);
                $safeValue = htmlspecialchars(
                    preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '',
                    ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8',
                );

                $cellXml[] = '<c r="' . $cellReference . '" t="inlineStr"><is><t xml:space="preserve">'
                    . $safeValue
                    . '</t></is></c>';
            }

            $xmlRows[] = '<row r="' . ($rowIndex + 1) . '">' . implode('', $cellXml) . '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . implode('', $xmlRows) . '</sheetData>'
            . '</worksheet>';
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>';
    }

    private function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Breakdown Report" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private function workbookRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>';
    }
}
