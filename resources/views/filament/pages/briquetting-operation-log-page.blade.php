<x-filament-panels::page>
    @include('operation-logs.partials.styles')

    <div class="operation-log-page">
        <div
            class="operation-log-export-overlay"
            id="briquetting-operation-log-export-overlay"
            hidden
            role="status"
            aria-live="polite"
        >
            <div class="operation-log-export-dialog">
                <span class="operation-log-export-spinner" aria-hidden="true"></span>
                <span>Generating PDF. Please wait…</span>
            </div>
        </div>

        <div
            class="operation-log-export-error"
            id="briquetting-operation-log-export-error"
            role="alert"
            hidden
        ></div>

        <section class="operation-log-card">
            <form
                id="briquetting-operation-log-filter-form"
                class="operation-log-filter-form"
                method="GET"
                action="{{ route('filament.admin.pages.briquetting-operation-logs') }}"
            >
                <div class="operation-log-filter-grid">
                    <div class="operation-log-field">
                        <label for="briquetting_start_date">Start date</label>
                        <input
                            id="briquetting_start_date"
                            name="start_date"
                            type="date"
                            value="{{ $filters['start_date'] ?? '' }}"
                        >
                        @error('start_date') <div class="operation-log-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="operation-log-field">
                        <label for="briquetting_end_date">End date</label>
                        <input
                            id="briquetting_end_date"
                            name="end_date"
                            type="date"
                            value="{{ $filters['end_date'] ?? '' }}"
                        >
                        @error('end_date') <div class="operation-log-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="operation-log-field">
                        <label for="briquetting_level">Log level</label>
                        <select id="briquetting_level" name="level">
                            <option value="">All levels</option>
                            @foreach ($logLevels as $logLevel)
                                <option
                                    value="{{ $logLevel }}"
                                    @selected(($filters['level'] ?? '') === $logLevel)
                                >{{ $logLevel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="operation-log-field">
                        <label for="briquetting_q">Search</label>
                        <input
                            id="briquetting_q"
                            name="q"
                            type="search"
                            maxlength="255"
                            value="{{ $filters['q'] ?? '' }}"
                            placeholder="Search details or component"
                        >
                    </div>
                    <div class="operation-log-filter-actions">
                        <button class="operation-log-button" type="submit" data-filter-submit>Apply filters</button>
                        <a
                            class="operation-log-button secondary"
                            href="{{ route('filament.admin.pages.briquetting-operation-logs') }}"
                        >Reset</a>
                        @if ($isFiltered)
                            <nav class="operation-log-actions" aria-label="Briquetting operation log actions">
                                <button
                                    class="operation-log-button excel"
                                    type="submit"
                                    form="briquetting-operation-log-filter-form"
                                    formaction="{{ route('briquetting-operation-logs.export-excel') }}"
                                    formmethod="GET"
                                >Export Excel</button>
                                <button
                                    class="operation-log-button dark"
                                    id="briquetting-operation-log-export"
                                    type="button"
                                    data-export-url="{{ route('briquetting-operation-logs.export-pdf') }}"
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
            <section class="operation-log-card">
                <div class="bds-initial-state" style="text-align: center; padding: 55px 20px;">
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
            <section class="operation-log-card">
                <div class="operation-log-table-wrap">
                    <table class="operation-log-table">
                        <thead>
                            <tr>
                                <th>No</th>
                                <th>Timestamp</th>
                                <th>Level</th>
                                <th>Code</th>
                                <th>Mapped description</th>
                                <th>Recommended action</th>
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
                                    <td>{{ $log->master->mapping_value }}</td>
                                    <td><pre class="operation-log-detail">{{ $log->master->description }}</pre></td>
                                    <td><pre class="operation-log-detail">{{ $log->master->recommended_action }}</pre></td>
                                    <td><pre class="operation-log-detail">{{ $log->message_detail }}</pre></td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="operation-log-empty" colspan="7">
                                        No operation logs found.
                                        <span class="operation-log-empty-hint">Try changing or clearing the filters.</span>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($logs->hasPages())
                    <nav class="operation-log-pagination" aria-label="Pagination">
                        <span class="operation-log-page-summary">
                        Showing {{ $logs->firstItem() }}–{{ $logs->lastItem() }} of {{ $logs->total() }}
                    </span>
                    <div class="operation-log-page-links">
                        @if ($logs->onFirstPage())
                            <span class="operation-log-page-link disabled" aria-disabled="true">Previous</span>
                        @else
                            <a class="operation-log-page-link" href="{{ $logs->previousPageUrl() }}">Previous</a>
                        @endif

                        @foreach ($logs->getUrlRange(max(1, $logs->currentPage() - 2), min($logs->lastPage(), $logs->currentPage() + 2)) as $page => $url)
                            <a
                                class="operation-log-page-link {{ $page === $logs->currentPage() ? 'current' : '' }}"
                                href="{{ $url }}"
                                @if ($page === $logs->currentPage()) aria-current="page" @endif
                            >{{ $page }}</a>
                        @endforeach

                        @if ($logs->hasMorePages())
                            <a class="operation-log-page-link" href="{{ $logs->nextPageUrl() }}">Next</a>
                        @else
                            <span class="operation-log-page-link disabled" aria-disabled="true">Next</span>
                        @endif
                    </div>
                </nav>
        @endif

        </section>
    @endif
        </div>

    <script>
        (() => {
            const form = document.getElementById('briquetting-operation-log-filter-form');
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
            const button = document.getElementById('briquetting-operation-log-export');
            const form = document.getElementById('briquetting-operation-log-filter-form');
            const overlay = document.getElementById('briquetting-operation-log-export-overlay');
            const errorMessage = document.getElementById('briquetting-operation-log-export-error');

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
                        ?? 'briquetting-operation-logs.pdf';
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
