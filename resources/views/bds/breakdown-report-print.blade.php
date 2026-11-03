<!DOCTYPE html>
<html lang="{{ $lang ?? 'id' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ ($lang ?? 'id') === 'id' ? 'Laporan Breakdown' : 'Breakdown Report' }} - {{ $startDate }} {{ ($lang ?? 'id') === 'id' ? 's.d.' : 'to' }} {{ $endDate }}</title>
    
    @include('bds.partials.report-styles')

    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #f1f5f9;
            font-family: 'Segoe UI', Arial, sans-serif;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }

        .no-print-bar {
            background-color: #0f172a;
            color: #ffffff;
            padding: 12px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
        }

        .no-print-bar h2 {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
        }

        .no-print-bar p {
            margin: 2px 0 0 0;
            font-size: 11px;
            color: #94a3b8;
        }

        .btn-action-group {
            display: flex;
            gap: 10px;
        }

        .btn-print-primary {
            background-color: #2563eb;
            color: #ffffff;
            border: none;
            padding: 8px 18px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-close-gray {
            background-color: #334155;
            color: #ffffff;
            border: none;
            padding: 8px 14px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }

        @media print {
            .no-print-bar { display: none !important; }
            body { background: #ffffff !important; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>

    @php
        $hasThis = isset($this);
        $lang = $lang ?? ($hasThis ? $this->reportLang : 'id');
        $isId = ($lang === 'id');
        
        $rawPrinter = Auth::user()?->name ?? 'Administrator';
        $cleanPrinter = trim(str_ireplace('BDS', '', $rawPrinter));
        $printer = !empty($cleanPrinter) ? $cleanPrinter : $rawPrinter;

        $prtTimestamp = $printTimestamp ?? date('d.m.Y H:i');
        $reports = $reports ?? collect();
    @endphp

    <div class="no-print-bar">
        <div>
            <h2>Breakdown Report - {{ $isId ? 'Pratinjau Cetak' : 'Print Preview' }}</h2>
            <p>{{ $isId ? 'Periode' : 'Period' }}: {{ $startDate }} {{ $isId ? 's.d.' : 'to' }} {{ $endDate }} | A4 Portrait</p>
        </div>
        <div class="btn-action-group">
            <button onclick="window.close()" class="btn-close-gray">{{ $isId ? 'Tutup Halaman' : 'Close Page' }}</button>
            <button onclick="window.print()" class="btn-print-primary">{{ $isId ? 'Cetak Dokumen (Ctrl+P)' : 'Print Document (Ctrl+P)' }}</button>
        </div>
    </div>

    <div class="bds-paper-canvas print-preview-canvas" style="padding-top: 24px; padding-bottom: 40px;">
        {{-- Panggil partial yang sama dengan halaman Filament agar isinya sinkron 100% --}}
        @include('bds.partials.breakdown-report-sheet')
    </div>

    <script>
        window.addEventListener('load', function() {
            setTimeout(function() {
                window.print();
            }, 400);
        });
    </script>
</body>
</html>