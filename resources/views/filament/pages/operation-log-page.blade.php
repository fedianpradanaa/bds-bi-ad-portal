<x-filament-panels::page>
    @include('operation-logs.partials.styles')

    <div class="operation-log-page">
        <div class="operation-log-export-overlay" id="operation-log-export-overlay" hidden role="status" aria-live="polite">
            <div class="operation-log-export-dialog">
                <span class="operation-log-export-spinner" aria-hidden="true"></span>
                <span>Generating PDF. Please wait…</span>
            </div>
        </div>

        <div class="operation-log-export-error" id="operation-log-export-error" role="alert" hidden></div>

        <section class="operation-log-card">
            <form
                id="operation-log-filter-form"
                class="operation-log-filter-form"
                method="GET"
                action="{{ route('filament.admin.pages.operation-logs') }}"
            >
                <div class="operation-log-filter-grid">
                    <div class="operation-log-field">
                        <label for="start_date">Start date</label>
                        <input id="start_date" name="start_date" type="date" value="{{ $filters['start_date'] ?? '' }}">
                        @error('start_date') <div class="operation-log-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="operation-log-field">
                        <label for="end_date">End date</label>
                        <input id="end_date" name="end_date" type="date" value="{{ $filters['end_date'] ?? '' }}">
                        @error('end_date') <div class="operation-log-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="operation-log-field">
                        <label for="level">Log level</label>
                        <select id="level" name="level">
                            <option value="">All levels</option>
                            @foreach ($logLevels as $logLevel)
                                <option value="{{ $logLevel }}" @selected(($filters['level'] ?? '') === $logLevel)>{{ $logLevel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="operation-log-field">
                        <label for="q">Search</label>
                        <input id="q" name="q" type="search" maxlength="255" value="{{ $filters['q'] ?? '' }}" placeholder="Search details or component">
                    </div>
                    <div class="operation-log-filter-actions">
                        <button class="operation-log-button" type="submit" data-filter-submit>Apply filters</button>
                        <a class="operation-log-button secondary" href="{{ route('filament.admin.pages.operation-logs') }}">Reset</a>
                        @if ($isFiltered)
                            <nav class="operation-log-actions" aria-label="Operation log actions">
                                <button
                                    class="operation-log-button excel"
                                    type="submit"
                                    form="operation-log-filter-form"
                                    formaction="{{ route('operation-logs.export-excel') }}"
                                    formmethod="GET"
                                >Export Excel</button>
                                <button
                                    class="operation-log-button dark"
                                    id="operation-log-export"
                                    type="button"
                                    data-export-url="{{ route('operation-logs.export-pdf') }}"
                                    data-error-message="The PDF could not be generated. Please try again."
                                >
                                    <span class="operation-log-export-label">Export PDF</span>
                                    <span class="operation-log-export-spinner" aria-hidden="true"></span>
                                </button>
                            </nav>
                        @endif
                    </div>
                </div>
            </form>
        </section>

        @include('operation-logs.partials.filter-loading')

        <div data-filter-results>
        @if (! $isFiltered)

            {{-- INITIAL STATE: BELUM ADA REPORT --}}

            <section class="operation-log-card">
                <div class="bds-initial-state" style="text-align: center; padding: 55px 20px;">

                    <svg xmlns="http://www.w3.org/2000/svg"
                        style="width: 48px; height: 48px; margin: 0 auto 16px; color: #94a3b8;"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor">

                        <path stroke-linecap="round"
                            stroke-linejoin="round"
                            stroke-width="1.5"
                            d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2-2z" />
                    </svg>

                    <h3 style="font-size: 16px; font-weight: 600; color: #1e293b; margin-bottom: 6px;">
                        No Report Displayed Yet
                    </h3>

                    <p style="font-size: 13px; color: #64748b; max-width: 400px; margin: 0 auto;">
                        Select at least one filter above and click
                        <strong>Apply filters</strong> to load the data.
                    </p>

                </div>
            </section>

        @else

            {{-- REPORT TABLE --}}

            <section class="operation-log-card">
                <div class="operation-log-table-wrap">
                    <table class="operation-log-table">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Timestamp</th>
                                <th>Level</th>
                                <th>Message details</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse ($logs as $log)
                                <tr>
                                    <td>{{ $logs->firstItem() + $loop->index }}</td>

                                    <td>{{ $log->timestamp->format('Y-m-d H:i:s.v') }}</td>

                                    <td>
                                        <span class="operation-log-badge {{ strtolower($log->log_level) }}">
                                            {{ $log->log_level }}
                                        </span>
                                    </td>

                                    <td>
                                        <pre class="operation-log-detail">{{ $log->message_detail }}</pre>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="operation-log-empty" colspan="4">
                                        No operation logs found.

                                        <span class="operation-log-empty-hint">
                                            Try changing or clearing the filters.
                                        </span>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- PAGINATION --}}

                @if ($logs->hasPages())
                    <nav class="operation-log-pagination" aria-label="Pagination">

                        <span class="operation-log-page-summary">
                            Showing {{ $logs->firstItem() }}–{{ $logs->lastItem() }}
                            of {{ $logs->total() }}
                        </span>

                        <div class="operation-log-page-links">

                            @if ($logs->onFirstPage())
                                <span class="operation-log-page-link disabled" aria-disabled="true">
                                    Previous
                                </span>
                            @else
                                <a class="operation-log-page-link" href="{{ $logs->previousPageUrl() }}">
                                    Previous
                                </a>
                            @endif

                            @foreach ($logs->getUrlRange(
                                max(1, $logs->currentPage() - 2),
                                min($logs->lastPage(), $logs->currentPage() + 2)
                            ) as $page => $url)

                                <a
                                    class="operation-log-page-link {{ $page === $logs->currentPage() ? 'current' : '' }}"
                                    href="{{ $url }}"
                                    @if ($page === $logs->currentPage()) aria-current="page" @endif
                                >
                                    {{ $page }}
                                </a>

                            @endforeach

                            @if ($logs->hasMorePages())
                                <a class="operation-log-page-link" href="{{ $logs->nextPageUrl() }}">
                                    Next
                                </a>
                            @else
                                <span class="operation-log-page-link disabled" aria-disabled="true">
                                    Next
                                </span>
                            @endif

                        </div>
                    </nav>
                @endif

            </section>

        @endif

        </div>
    </div>

    <script>
        (() => {
            const form = document.getElementById('operation-log-filter-form');
            const submitButton = form?.querySelector('[data-filter-submit]');
            const loading = document.querySelector('[data-filter-loading]');
            const results = document.querySelector('[data-filter-results]');

            form?.addEventListener('submit', (event) => {
                if (
                    (event.submitter && event.submitter !== submitButton)
                    || !submitButton
                    || !loading
                    || !results
                ) {
                    return;
                }

                form.setAttribute('aria-busy', 'true');
                submitButton.disabled = true;
                loading.hidden = false;
                results.hidden = true;
            });
        })();

        (() => {
            const button = document.getElementById('operation-log-export');
            const form = document.querySelector('.operation-log-filter-grid')?.closest('form');
            const overlay = document.getElementById('operation-log-export-overlay');
            const errorMessage = document.getElementById('operation-log-export-error');

            if (!button || !form || !overlay || !errorMessage) {
                return;
            }

            button.addEventListener('click', async () => {
                if (button.disabled) {
                    return;
                }

                button.disabled = true;
                overlay.hidden = false;
                errorMessage.hidden = true;
                errorMessage.textContent = '';

                try {
                    const url = new URL(button.dataset.exportUrl, window.location.origin);
                    for (const [key, value] of new FormData(form).entries()) {
                        if (typeof value === 'string' && value !== '') {
                            url.searchParams.set(key, value);
                        }
                    }

                    const response = await fetch(url, {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/pdf' },
                    });

                    if (!response.ok || !response.headers.get('content-type')?.includes('application/pdf')) {
                        throw new Error(button.dataset.errorMessage);
                    }

                    const blob = await response.blob();
                    const downloadUrl = URL.createObjectURL(blob);
                    const link = document.createElement('a');
                    link.href = downloadUrl;
                    link.download = response.headers.get('content-disposition')?.match(/filename="?([^";]+)"?/i)?.[1]
                        ?? 'bds-operation-logs.pdf';
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                    URL.revokeObjectURL(downloadUrl);
                } catch (error) {
                    errorMessage.textContent = error instanceof Error ? error.message : button.dataset.errorMessage;
                    errorMessage.hidden = false;
                } finally {
                    overlay.hidden = true;
                    button.disabled = false;
                }
            });
        })();
    </script>
</x-filament-panels::page>
