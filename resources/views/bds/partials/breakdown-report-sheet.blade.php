@php
    $hasThis = isset($this);
    $lang = $reportLang ?? ($lang ?? ($hasThis ? ($this->reportLang ?? 'id') : 'id'));
    $lang = $lang === 'en' ? 'en' : 'id';
    
    $isId = ($lang === 'id');
    
    $rawPrinter = Auth::user()?->name ?? 'Administrator';
    $cleanPrinter = trim(str_ireplace('BDS', '', $rawPrinter));
    $printer = !empty($cleanPrinter) ? $cleanPrinter : $rawPrinter;

    $prtTimestamp = date('d.m.Y H:i');
    $service = app(\App\Services\Bds\BreakdownReportService::class);
    
    // AMBIL DATA DARI SERVICE BERDASARKAN RENTANG TANGGAL
    $startDateInput = $startDate ?? ($hasThis ? ($this->startDate ?? null) : null);
    $endDateInput = $endDate ?? ($hasThis ? ($this->endDate ?? null) : null);
    
    $reports = $reports ?? ($startDateInput && $endDateInput 
        ? $service->getReportsByDateRange($startDateInput, $endDateInput) 
        : collect());
@endphp

<div class="bds-paper-sheet" style="border-radius: 0 !important;">
    {{-- Header Top with BI Logo --}}
    <div class="doc-header-top">
        <img src="{{ asset('images/bank_indonesia_logo.png') }}" alt="Bank Indonesia" class="doc-bi-logo">
        
        {{-- Tombol Pengubah Bahasa (English / Indonesia) --}}
        <div class="no-print" style="display: flex; gap: 6px; align-items: center;">
            <span style="font-size: 11px; font-weight: 700; color: #475569;">{{ $isId ? 'Bahasa:' : 'Language:' }}</span>
            <button type="button" wire:click="$set('reportLang', 'en')" 
                style="padding: 3px 8px; font-size: 11px; font-weight: 600; border-radius: 0 !important; border: 1px solid #cbd5e1; background: {{ $lang === 'en' ? '#2563eb' : '#f8fafc' }}; color: {{ $lang === 'en' ? '#fff' : '#334155' }}; cursor: pointer;">
                EN
            </button>
            <button type="button" wire:click="$set('reportLang', 'id')" 
                style="padding: 3px 8px; font-size: 11px; font-weight: 600; border-radius: 0 !important; border: 1px solid #cbd5e1; background: {{ $lang === 'id' ? '#2563eb' : '#f8fafc' }}; color: {{ $lang === 'id' ? '#fff' : '#334155' }}; cursor: pointer;">
                ID
            </button>
        </div>
    </div>

    <div class="doc-system-line">
        <div class="doc-system-label">{{ $isId ? 'Sistem Peracikan Uang Kertas :' : 'Banknote Processing System :' }}</div>
        <div class="doc-system-center">BDS</div>
        <div style="width: 35%;"></div>
    </div>

    {{-- Garis Pembatas Di Atas Judul --}}
    <div class="doc-divider-black" style="margin-bottom: 4px;"></div>

    <div class="doc-title-line" style="padding: 4px 0;">
        <div class="doc-main-title">{{ $isId ? 'Laporan Breakdown & Event Sistem' : 'System Breakdown & Event Report' }}</div>
        <div class="doc-page-counter">
            <span>{{ $isId ? 'Halaman' : 'Page' }}</span>
            <span>1/1</span>
        </div>
    </div>

    {{-- Garis Pembatas Di Bawah Judul --}}
    <div class="doc-divider-black" style="margin-top: 4px;"></div>

    {{-- Meta Block --}}
    <div class="doc-meta-block" style="margin-top: 8px;">
        <div>
            <div>{{ $isId ? 'Rentang Waktu' : 'Requested timeframe' }} &nbsp;&nbsp;&nbsp;&nbsp;:</div>
            <div class="doc-meta-subtitle">{{ $isId ? 'Rekapitulasi Event & Breakdown' : 'Event & Breakdown Summary' }}</div>
        </div>
        <div class="text-right">
            <div>{{ $startDate ?? '-' }} {{ $isId ? 's.d.' : 'to' }} {{ $endDate ?? '-' }}</div>
        </div>
    </div>

    {{-- Tabel Data --}}
    {{-- Tabel Data dengan Garis Tepi dan Sel yang Disamakan Total --}}
    <div class="doc-table-card" style="border: 1px solid #d1d5db !important; border-radius: 0 !important; overflow: hidden;">
        <table class="doc-table" style="border-collapse: collapse; width: 100%; border: 1px solid #d1d5db !important;">
            <thead>
                <tr style="background-color: #e5e7eb !important;">
                    <th style="width: 35px; border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;" class="text-center">No</th>
                    <th style="width: 85px; border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;">{{ $isId ? 'Tanggal' : 'Date' }}</th>
                    <th style="width: 100px; border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;" class="text-center">{{ $isId ? 'Waktu Breakdown' : 'Time of Breakdown' }}</th>
                    <th style="width: 85px; border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;" class="text-center">{{ $isId ? 'Durasi' : 'Duration of Breakdown' }}</th>
                    <th style="width: 140px; border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;">{{ $isId ? 'Unit' : 'The Unit' }}</th>
                    <th style="border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;">{{ $isId ? 'Detail Breakdown' : 'Breakdown Details' }}</th>
                    <th style="width: 180px; border: 1px solid #d1d5db !important; padding: 4px 6px; font-weight: 700;">{{ $isId ? 'Tindak Lanjut' : 'Follow-Up' }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($reports as $index => $rep)
                    @php
                        $rawDesc = ($lang === 'id') ? ($rep->ind_description ?? $rep->eng_description) : ($rep->eng_description ?? $rep->ind_description);
                        $parsed = $service->parseDescription($rawDesc, $lang);
                        $timeOnly = $rep->event_start ? date('H:i:s', strtotime($rep->event_start)) : '-';
                    @endphp
                    <tr>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px;" class="text-center">{{ $index + 1 }}</td>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px;">{{ $rep->date }}</td>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px;" class="text-center">{{ $timeOnly }}</td>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px;" class="text-center font-mono">{{ $rep->duration }}</td>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px;" class="text-bold">
                            @php
                                $unitNames = $isId
                                    ? [
                                        1 => 'Unit Transfer (Unit 1)',
                                        2 => 'Palletisasi & Depalletisasi (Unit 2)',
                                        3 => 'Unit Feeder (Unit 3)',
                                        4 => 'Unit Shredder (Unit 4)',
                                        5 => 'Sistem Briquetting (Unit 5)',
                                    ]
                                    : [
                                        1 => 'Transfer Unit (Unit 1)',
                                        2 => 'Palletization & De-palletization (Unit 2)',
                                        3 => 'Feeder Unit (Unit 3)',
                                        4 => 'Shredder Unit (Unit 4)',
                                        5 => 'Briquetting System (Unit 5)',
                                    ];
                                $unitLabel = $unitNames[$rep->applicable_unit] ?? ($rep->assembly_group ?? ($isId ? 'Sistem Umum' : 'General System'));
                            @endphp
                            {{ $unitLabel }} <br>
                            <small style="color: #64748b; font-weight: normal;">Event: {{ $rep->event_number }}</small>
                        </td>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px;">{{ $parsed['details'] }}</td>
                        <td style="border: 1px solid #d1d5db !important; padding: 4px 6px; color: #334155;">{{ $parsed['follow_up'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="border: 1px solid #d1d5db !important; padding: 24px; color: #64748b; font-style: italic;" class="text-center">
                            {{ $isId ? 'Tidak ada data breakdown pada rentang tanggal tersebut.' : 'No breakdown data found for this date range.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Footer --}}
    <div class="doc-sheet-footer">
        <div class="doc-sheet-footer-inner">
            <table class="doc-footer-table">
                <tr>
                    <td class="doc-footer-label">{{ $isId ? 'Dicetak Oleh :' : 'Printed By :' }}</td>
                    <td class="doc-footer-value"><span class="doc-underlined">{{ $printer }}</span></td>
                </tr>
                <tr>
                    <td class="doc-footer-label">{{ $isId ? 'Dicetak Tanggal :' : 'Printed Date :' }}</td>
                    <td class="doc-footer-value"><span class="doc-underlined">{{ $prtTimestamp }}</span></td>
                </tr>
            </table>
        </div>
    </div>
</div>