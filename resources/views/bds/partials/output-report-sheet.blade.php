@php
    $fmtNum = function ($val) {
        $formatted = number_format((float)($val ?? 0), 2, ',', '.');
        return str_ends_with($formatted, ',00') ? substr($formatted, 0, -3) : $formatted;
    };
    $timeframeDisplay = $reportData['timeframe_display'] ?? '';
    $timeframeParts = explode(' - ', $timeframeDisplay, 2);
    $isSingleDayTimeframe = count($timeframeParts) === 2
        && substr($timeframeParts[0], 0, 10) === substr($timeframeParts[1], 0, 10);
@endphp

@if ($hasData && $reportData)
    <div class="bds-paper-sheet">
        {{-- Header Top with BI Logo matching Production Report --}}
        <div class="doc-header-top">
            <img src="{{ asset('images/bank_indonesia_logo.png') }}" alt="Bank Indonesia" class="doc-bi-logo">
        </div>

        <div class="doc-system-line">
            <div class="doc-system-label">Sistem Peracikan Uang Kertas :</div>
            <div class="doc-system-center">BDS SC 1000/2</div>
            <div style="width: 35%; text-align: right; font-size: 11px;">
                System ID: <strong>{{ $reportData['system_id'] ?? 'BDS' }}</strong>
            </div>
        </div>

        <div class="doc-title-line">
            <div class="doc-main-title">Laporan Output Operasional (Briquettes Summary)</div>
            <div class="doc-page-counter">
                <span>Halaman</span>
                <span>1/1</span>
            </div>
        </div>

        <div class="doc-divider-black"></div>

        {{-- Eckelmann Output Report Original Section --}}
        <div class="eckelmann-container">
            <div class="eckelmann-header-title">
                <h3>Briquetting report</h3>
            </div>

            <div class="eckelmann-timeframe-row">
                <div class="eckelmann-timeframe-label">
                    Requested timeframe{{ $isSingleDayTimeframe ? ' (1 day)' : '' }}
                </div>
                <div>{{ $timeframeDisplay }}</div>
            </div>

            <hr class="eckelmann-divider-black">

            {{-- Metadata Grid --}}
            <div>
                <div class="eckelmann-meta-row">
                    <div class="eckelmann-meta-label">Press started:</div>
                    <div>{{ $reportData['press_started'] }}</div>
                </div>
                <div class="eckelmann-meta-row">
                    <div class="eckelmann-meta-label">Press ended:</div>
                    <div>{{ $reportData['press_ended'] }}</div>
                </div>
                <div class="eckelmann-meta-row">
                    <div class="eckelmann-meta-label">Press operational time:</div>
                    <div>{{ $reportData['press_operational_time'] }}</div>
                </div>
                <div class="eckelmann-meta-row" style="margin-top: 14px;">
                    <div class="eckelmann-meta-label">Printed:</div>
                    <div>{{ $reportData['printed'] }}</div>
                </div>
            </div>

            <hr class="eckelmann-divider-black">

            <div class="eckelmann-total-header" style="display: flex; justify-content: space-between; align-items: baseline; border-bottom: 1px solid #000; padding-bottom: 5px;">
                <span>Daily Output</span>
                <span style="font-size: 11px; font-weight: 400;">{{ $reportData['raw_date'] ?? $selectedDate ?? '' }}</span>
            </div>

            @foreach ([1, 2] as $pressNumber)
                @php
                    $pressKey = 'press_' . $pressNumber;
                    $pressData = $reportData[$pressKey] ?? [];
                @endphp
                <div class="eckelmann-press-block">
                    <div class="eckelmann-press-title"><u>Press {{ $pressNumber }}:</u></div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Briquettes Weight (kg):</div>
                        <div>{{ $fmtNum($pressData['weight_kg'] ?? 0) }}</div>
                    </div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Briquettes Count:</div>
                        <div>{{ number_format($pressData['briquettes_count'] ?? 0, 0, ',', '.') }}</div>
                    </div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Duration (hh:mm:ss):</div>
                        <div>{{ $pressData['duration'] ?? '00:00:00' }}</div>
                    </div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Throughput (kg/h):</div>
                        <div>{{ $fmtNum($pressData['throughput_kg_h'] ?? 0) }}</div>
                    </div>
                </div>
            @endforeach

            <hr class="eckelmann-divider-black" style="margin: 4px 0 10px;">

            <div class="eckelmann-total-header" style="display: flex; justify-content: space-between; align-items: baseline; border-bottom: 1px solid #000; padding-bottom: 5px;">
                <span>Cumulative Output</span>
                <span style="font-size: 11px; font-weight: 400;">Sampai {{ $reportData['raw_date'] ?? $selectedDate ?? '' }}</span>
            </div>

            @foreach ([1, 2] as $pressNumber)
                @php
                    $pressKey = 'press_' . $pressNumber;
                    $totalData = $reportData['total'][$pressKey] ?? [];
                @endphp
                <div class="eckelmann-press-block">
                    <div class="eckelmann-press-title"><u>Press {{ $pressNumber }}:</u></div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Briquettes Weight (kg):</div>
                        <div>{{ $fmtNum($totalData['weight_kg'] ?? 0) }}</div>
                    </div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Briquettes Count:</div>
                        <div>{{ number_format($totalData['count'] ?? 0, 0, ',', '.') }}</div>
                    </div>
                    <div class="eckelmann-press-row">
                        <div class="eckelmann-press-label">Weight of Briquette (g):</div>
                        <div>{{ $fmtNum($totalData['weight_per_briquette_g'] ?? 1550) }}</div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Bottom Section pinned to the bottom of the page --}}
        <div class="doc-sheet-bottom-section" style="margin-top: auto;">
            <hr class="eckelmann-divider-black">

            <div class="eckelmann-subfooter-line">
                <div>{{ $reportData['raw_date'] ?? $selectedDate ?? '' }}</div>
                <div>Page 1 / 1</div>
            </div>

            {{-- Signatures for Pemimpin Pelaksana & Pengawas --}}
            <div class="doc-signature-block" style="margin-top: 10px; margin-bottom: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 10px;">
                    <div style="font-size: 12px; color: #000; margin-bottom: 6px;">
                        <div style="margin-bottom: 4px;">
                            Pemimpin Pelaksana : &nbsp;<span class="doc-underlined">{{ $supervisorName }}</span> &nbsp;(<span class="doc-underlined">{{ $supervisorNip }}</span>)
                        </div>
                        <div>
                            Pengawas : &nbsp;<span class="doc-underlined">{{ $teamLeaderName }}</span> &nbsp;(<span class="doc-underlined">{{ $teamLeaderNip }}</span>)
                        </div>
                    </div>
                    <div style="display: flex; gap: 20px; align-items: flex-end;">
                        <div style="text-align: center; width: 140px;">
                            <div style="font-size: 11px; font-weight: 700; margin-bottom: 4px; color: #000;">{{ $teamLeaderName !== '-' ? $teamLeaderName : 'Pengawas' }}</div>
                            <div class="doc-signature-box" style="margin: 0 auto; width: 90px; height: 50px;"></div>
                        </div>
                        <div style="text-align: center; width: 140px;">
                            <div style="font-size: 11px; font-weight: 700; margin-bottom: 4px; color: #000;">{{ $supervisorName !== '-' ? $supervisorName : 'Pemimpin Pelaksana' }}</div>
                            <div class="doc-signature-box" style="margin: 0 auto; width: 90px; height: 50px;"></div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Sheet Footer matching Production Report --}}
            <div class="doc-sheet-footer" style="padding-top: 2px;">
                <div class="doc-sheet-footer-inner">
                    <table class="doc-footer-table">
                        <tr>
                            <td class="doc-footer-label">Dicetak Oleh :</td>
                            <td class="doc-footer-value"><span class="doc-underlined">{{ $printer }}</span></td>
                        </tr>
                        <tr>
                            <td class="doc-footer-label">Dicetak Tanggal :</td>
                            <td class="doc-footer-value"><span class="doc-underlined">{{ $printTimestamp }}</span></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>
@else
    {{-- Empty State --}}
    <div class="bds-paper-sheet" style="min-height: 350px; justify-content: center; align-items: center; text-align: center;">
        <div class="p-8">
            <svg class="mx-auto h-12 w-12 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            </svg>
            <h3 class="mt-2 text-sm font-semibold text-gray-900">Laporan Output Tidak Ditemukan</h3>
            <p class="mt-1 text-xs text-gray-500">
                Tidak ada file data <code>BR_Report</code> untuk tanggal <strong>{{ $selectedDate }}</strong> di server MHS.
            </p>
            @if (! empty($availableDates))
                <div class="mt-4">
                    <p class="text-xs text-gray-600 mb-2">Tanggal laporan yang tersedia:</p>
                    <div class="flex flex-wrap justify-center gap-1.5">
                        @foreach ($availableDates as $ad)
                            <button type="button" wire:click="$set('selectedDate', '{{ $ad }}')"
                                class="px-2.5 py-1 text-xs rounded bg-indigo-50 text-indigo-700 hover:bg-indigo-100 font-medium">
                                {{ $ad }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </div>
@endif