<div class="operation-log-loading" data-filter-loading hidden role="status" aria-live="polite">
    <div class="operation-log-skeleton-heading"></div>
    <div class="operation-log-skeleton-table" aria-hidden="true">
        @foreach (range(1, 6) as $row)
            <div class="operation-log-skeleton-row">
                @foreach (range(1, 5) as $column)
                    <div class="operation-log-skeleton-line"></div>
                @endforeach
            </div>
        @endforeach
    </div>
    <div class="operation-log-loading-label">Loading operation logs…</div>
</div>
