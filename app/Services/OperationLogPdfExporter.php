<?php

namespace App\Services;

use App\Models\OperationLog;
use Illuminate\Support\Str;
use RuntimeException;

class OperationLogPdfExporter
{
    private const PAGE_WIDTH = 842;

    private const PAGE_HEIGHT = 595;

    private const ROW_LINE_HEIGHT = 10;

    private const PAGE_LEFT = 36;

    private const PAGE_RIGHT = 806;

    /**
     * @param  iterable<OperationLog>  $logs
     * @param  array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}  $filters
     * @param  array<string, string>  $additionalColumns
     */
    public function render(
        iterable $logs,
        int $totalLogs,
        array $filters,
        string $printedBy,
        string $printedAt,
        string $reportTitle = 'BDS - OPERATION LOG',
        array $additionalColumns = []
    ): string {
        $headers = array_merge(['No', 'Timestamp', 'Level'], array_values($additionalColumns), ['Message details']);
        if ($additionalColumns === []) {
            $columnWidths = [42, 166, 60, 502];
        } else {
            $columnWidths = [34, 110, 40];
            $remainingWidth = self::PAGE_RIGHT - self::PAGE_LEFT - array_sum($columnWidths) - 216;
            $headerWeights = array_map(
                static fn (string $header): int => max(8, mb_strlen($header)),
                array_values($additionalColumns)
            );
            $totalWeight = array_sum($headerWeights);
            $allocatedWidth = 0;

            foreach ($headerWeights as $index => $weight) {
                $width = $index === array_key_last($headerWeights)
                    ? $remainingWidth - $allocatedWidth
                    : (int) floor($remainingWidth * $weight / $totalWeight);
                $columnWidths[] = $width;
                $allocatedWidth += $width;
            }

            $columnWidths[] = 216;
        }
        $columnBorders = [self::PAGE_LEFT];
        foreach ($columnWidths as $width) {
            $columnBorders[] = end($columnBorders) + $width;
        }
        $columnCharacterLimits = array_map(
            static fn (int $width): int => max(6, (int) floor(($width - 8) / 4.3)),
            $columnWidths
        );

        $pages = [];
        $pageCommands = [];
        $rowY = $this->startPage($pageCommands, $filters, $reportTitle, $headers, $columnBorders);
        $rowNumber = 0;

        foreach ($logs as $log) {
            $rowNumber++;
            $cells = [
                (string) $rowNumber,
                $log->timestamp->format('Y-m-d H:i:s.v'),
                $log->log_level,
            ];
            foreach (array_keys($additionalColumns) as $attribute) {
                $cells[] = (string) ($log->getAttribute($attribute) ?? '');
            }
            $cells[] = $log->message_detail;
            $wrappedCells = [];

            foreach ($cells as $column => $value) {
                $wrappedCells[] = $this->wrap((string) $value, $columnCharacterLimits[$column]);
            }

            $lineOffset = 0;
            $totalLines = max(array_map('count', $wrappedCells));

            while ($lineOffset < $totalLines) {
                $availableLines = (int) floor(($rowY - 66) / self::ROW_LINE_HEIGHT);
                if ($availableLines < 1) {
                    $pages[] = implode("\n", $pageCommands);
                    $pageCommands = [];
                    $rowY = $this->startPage($pageCommands, $filters, $reportTitle, $headers, $columnBorders);

                    continue;
                }

                $linesInChunk = min($availableLines, $totalLines - $lineOffset);
                $this->drawRow(
                    $pageCommands,
                    $wrappedCells,
                    $lineOffset,
                    $linesInChunk,
                    $rowY,
                    $columnBorders
                );
                $rowY -= ($linesInChunk * self::ROW_LINE_HEIGHT) + 4;
                $lineOffset += $linesInChunk;

                if ($lineOffset < $totalLines) {
                    $pages[] = implode("\n", $pageCommands);
                    $pageCommands = [];
                    $rowY = $this->startPage($pageCommands, $filters, $reportTitle, $headers, $columnBorders);
                }
            }
        }

        if ($pageCommands === []) {
            $rowY = $this->startPage($pageCommands, $filters, $reportTitle, $headers, $columnBorders);
        }

        $pages[] = implode("\n", $pageCommands);

        $pageCount = count($pages);
        foreach ($pages as $index => &$content) {
            $content .= "\n".$this->textAt(36, 42, 'Total logs: '.number_format($totalLogs, 0, ',', '.'), 8, true);
            $content .= "\n".$this->textAt(500, 48, 'Printed by: '.Str::limit($printedBy, 32), 8);
            $content .= "\n".$this->textAt(500, 32, 'Printed date: '.$printedAt.' WIB', 8);
            $content .= "\n0.11 0.30 0.85 RG 0.8 w 565 45 m 790 45 l S";
            $content .= "\n0.11 0.30 0.85 RG 0.8 w 565 29 m 790 29 l S";
            $content .= "\n".$this->textAt(725, 491, 'Page '.($index + 1).' / '.$pageCount, 8, true);
        }
        unset($content);

        return $this->buildPdf($pages, $this->loadLogo());
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array{start_date?: string|null, end_date?: string|null, level?: string|null, q?: string|null}  $filters
     * @param  array<int, string>  $headers
     * @param  array<int, int>  $columnBorders
     */
    private function startPage(
        array &$commands,
        array $filters,
        string $reportTitle,
        array $headers,
        array $columnBorders
    ): int {
        $commands[] = 'q 138 0 0 44 36 538 cm /Logo Do Q';
        $commands[] = $this->textAt(385, 520, 'BDS', 10, true);
        $commands[] = $this->textAt(690, 520, 'System ID: BDS', 8);
        $commands[] = '0 0 0 RG 0.8 w 36 510 m 806 510 l S';
        $commands[] = $this->textAt(36, 491, $reportTitle, 13, true);
        $commands[] = '0 0 0 RG 0.8 w 36 481 m 806 481 l S';

        $period = 'All dates';
        if (! empty($filters['start_date']) || ! empty($filters['end_date'])) {
            $period = ($filters['start_date'] ?? 'Beginning').' to '.($filters['end_date'] ?? 'Latest');
        }
        $commands[] = $this->textAt(36, 461, 'Requested timeframe:', 8);
        $commands[] = $this->textAt(150, 461, $period, 8, true);

        $filterSummary = 'Log level: '.($filters['level'] ?? 'All');
        if (! empty($filters['q'])) {
            $filterSummary .= ' | Search: '.Str::limit($filters['q'], 90);
        }
        $commands[] = $this->textAt(36, 444, $filterSummary, 8);

        $commands[] = '0.90 0.91 0.92 rg 36 410 770 21 re f';

        foreach ($headers as $column => $header) {
            $commands[] = $this->textAt($columnBorders[$column] + 4, 417, $header, 7, true);
        }

        $commands[] = sprintf('0 0 0 RG 0.6 w %d 410 m %d 410 l S', self::PAGE_LEFT, self::PAGE_RIGHT);
        foreach ($columnBorders as $border) {
            $commands[] = sprintf('0.61 0.64 0.68 RG 0.45 w %d 410 m %d 431 l S', $border, $border);
        }

        return 410;
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array<int, array<int, string>>  $cells
     * @param  array<int, int>  $columnBorders
     */
    private function drawRow(
        array &$commands,
        array $cells,
        int $offset,
        int $lineCount,
        int $top,
        array $columnBorders
    ): void {
        $bottom = $top - ($lineCount * self::ROW_LINE_HEIGHT) - 4;
        for ($column = 0; $column < count($cells); $column++) {
            for ($line = 0; $line < $lineCount; $line++) {
                $text = $cells[$column][$offset + $line] ?? '';
                if ($text === '') {
                    continue;
                }

                $commands[] = $this->textAt(
                    $columnBorders[$column] + 4,
                    $top - 12 - ($line * self::ROW_LINE_HEIGHT),
                    $text,
                    7,
                    $column === 2
                );
            }
        }

        $commands[] = sprintf(
            '0.61 0.64 0.68 RG 0.45 w %d %.2f m %d %.2f l S',
            self::PAGE_LEFT,
            $bottom,
            self::PAGE_RIGHT,
            $bottom
        );
        foreach ($columnBorders as $border) {
            $commands[] = sprintf('0.61 0.64 0.68 RG 0.45 w %d %d m %d %.2f l S', $border, $top, $border, $bottom);
        }
    }

    /**
     * @return array<int, string>
     */
    private function wrap(string $value, int $characterLimit): array
    {
        $wrapped = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $value)) as $line) {
            $line = $line === '' ? ' ' : $line;
            $characters = mb_str_split($line);
            foreach (array_chunk($characters, $characterLimit) as $chunk) {
                $wrapped[] = implode('', $chunk);
            }
        }

        return $wrapped === [] ? [' '] : $wrapped;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}|null  $color
     */
    private function textAt(
        float|int $x,
        float|int $y,
        string $text,
        int $fontSize,
        bool $bold = false,
        ?array $color = null
    ): string {
        $color ??= [0.12, 0.16, 0.22];
        $encodedText = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($encodedText === false) {
            throw new RuntimeException('Unable to encode operation log text for PDF output.');
        }

        return sprintf(
            'BT /F%s %d Tf %.3f %.3f %.3f rg 1 0 0 1 %.2f %.2f Tm <%s> Tj ET',
            $bold ? '2' : '1',
            $fontSize,
            $color[0],
            $color[1],
            $color[2],
            $x,
            $y,
            strtoupper(bin2hex($encodedText))
        );
    }

    /**
     * @return array{data: string, width: int, height: int}
     */
    private function loadLogo(): array
    {
        $logoPath = public_path('images/bank_indonesia_logo.png');
        if (! is_file($logoPath)) {
            throw new RuntimeException('The Bank Indonesia logo is missing from public/images.');
        }

        if (! function_exists('imagecreatefrompng') || ! function_exists('imagejpeg')) {
            throw new RuntimeException('The GD extension is required to include the Bank Indonesia logo in the PDF.');
        }

        $source = imagecreatefrompng($logoPath);
        if ($source === false) {
            throw new RuntimeException('Unable to read the Bank Indonesia logo.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $background = imagecreatetruecolor($width, $height);
        if ($background === false) {
            imagedestroy($source);
            throw new RuntimeException('Unable to prepare the Bank Indonesia logo for PDF output.');
        }

        $white = imagecolorallocate($background, 255, 255, 255);
        imagefill($background, 0, 0, $white);
        imagecopy($background, $source, 0, 0, 0, 0, $width, $height);
        ob_start();
        $encoded = imagejpeg($background, null, 90);
        $data = ob_get_clean();
        imagedestroy($source);
        imagedestroy($background);

        if (! $encoded || ! is_string($data)) {
            throw new RuntimeException('Unable to encode the Bank Indonesia logo for PDF output.');
        }

        return ['data' => $data, 'width' => $width, 'height' => $height];
    }

    /**
     * @param  array<int, string>  $pageContents
     * @param  array{data: string, width: int, height: int}  $logo
     */
    private function buildPdf(array $pageContents, array $logo): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $pageIds = [];
        $logoId = 5 + (count($pageContents) * 2);

        foreach ($pageContents as $index => $content) {
            $pageId = 5 + ($index * 2);
            $contentId = $pageId + 1;
            $pageIds[] = $pageId.' 0 R';
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << /Logo %d 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $logoId,
                $contentId
            );
            $objects[$contentId] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }

        $objects[$logoId] = sprintf(
            '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>'."\nstream\n%s\nendstream",
            $logo['width'],
            $logo['height'],
            strlen($logo['data']),
            $logo['data']
        );
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageIds).'] /Count '.count($pageIds).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $objectId => $object) {
            $offsets[$objectId] = strlen($pdf);
            $pdf .= $objectId." 0 obj\n".$object."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $objectCount = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$objectCount}\n0000000000 65535 f \n";
        for ($objectId = 1; $objectId < $objectCount; $objectId++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$objectId]);
        }

        $pdf .= "trailer\n<< /Size {$objectCount} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

        return $pdf;
    }
}
