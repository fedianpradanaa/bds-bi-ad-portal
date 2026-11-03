<style>
    .operation-log-page,
    .operation-log-page * {
        box-sizing: border-box;
    }

    .operation-log-page {
        color: #0f172a;
        background: #f1f5f9;
        font-family: 'Segoe UI', Arial, sans-serif;
        width: 100%;
        min-width: 0;
        max-width: 1600px;
        margin: 0 auto;
        padding: 24px;
    }

    .operation-log-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        box-shadow: 0 1px 3px rgb(15 23 42 / 5%);
    }

    .operation-log-actions,
    .operation-log-filter-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
    }

    .operation-log-button {
        display: inline-flex;
        min-height: 38px;
        align-items: center;
        justify-content: center;
        gap: 7px;
        border: 1px solid transparent;
        border-radius: 6px;
        padding: 8px 14px;
        background: #6366f1;
        color: #fff;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: background-color .15s ease, box-shadow .15s ease, transform .15s ease;
    }

    .operation-log-button:hover {
        background: #4f46e5;
        color: #fff;
        box-shadow: 0 4px 10px rgb(79 70 229 / 18%);
        transform: translateY(-1px);
    }

    .operation-log-button.secondary {
        border-color: #cbd5e1;
        background: #fff;
        color: #334155;
    }

    .operation-log-button.secondary:hover {
        background: #f8fafc;
    }

    .operation-log-button.dark {
        background: #0f172a;
    }

    .operation-log-button.excel {
        background: #15803d;
    }

    .operation-log-button.excel:hover {
        background: #166534;
    }

    .operation-log-button:disabled {
        cursor: wait;
        opacity: .7;
        transform: none;
    }

    .operation-log-export-spinner {
        display: none;
        width: 15px;
        height: 15px;
        flex: 0 0 15px;
        border: 2px solid currentColor;
        border-right-color: transparent;
        border-radius: 50%;
        animation: operation-log-spin .7s linear infinite;
    }

    .operation-log-button:disabled .operation-log-export-spinner,
    .operation-log-export-dialog .operation-log-export-spinner {
        display: inline-block;
    }

    .operation-log-export-overlay:not([hidden]) {
        position: fixed;
        z-index: 9999;
        inset: 0;
        display: grid;
        place-items: center;
        background: rgb(15 23 42 / 45%);
    }

    .operation-log-export-dialog {
        display: flex;
        align-items: center;
        gap: 12px;
        border-radius: 10px;
        padding: 20px 24px;
        background: #fff;
        color: #0f172a;
        font-size: 14px;
        font-weight: 600;
        box-shadow: 0 12px 32px rgb(15 23 42 / 20%);
    }

    .operation-log-export-dialog .operation-log-export-spinner {
        width: 22px;
        height: 22px;
        flex-basis: 22px;
        color: #4f46e5;
    }

    .operation-log-export-error:not([hidden]) {
        margin-bottom: 16px;
        border: 1px solid #fecaca;
        border-radius: 7px;
        padding: 11px 14px;
        background: #fef2f2;
        color: #b91c1c;
        font-size: 13px;
    }

    @keyframes operation-log-spin {
        to {
            transform: rotate(360deg);
        }
    }

    @keyframes operation-log-shimmer {
        to {
            transform: translateX(100%);
        }
    }

    @keyframes operation-log-fade-in {
        from {
            opacity: 0;
            transform: translateY(4px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .operation-log-card {
        margin-bottom: 18px;
        padding: 18px 20px;
    }

    .operation-log-filter-form[aria-busy="true"] {
        cursor: progress;
    }

    .operation-log-field input:focus,
    .operation-log-field select:focus {
        border-color: #6366f1;
        outline: 3px solid rgb(99 102 241 / 15%);
    }

    .operation-log-loading[hidden],
    [data-filter-results][hidden] {
        display: none !important;
    }

    .operation-log-loading {
        margin-bottom: 18px;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 20px;
        background: #fff;
        box-shadow: 0 1px 3px rgb(15 23 42 / 5%);
        animation: operation-log-fade-in .2s ease-out;
    }

    .operation-log-skeleton-heading,
    .operation-log-skeleton-line {
        position: relative;
        overflow: hidden;
        border-radius: 5px;
        background: #eef2f7;
    }

    .operation-log-skeleton-heading::after,
    .operation-log-skeleton-line::after {
        position: absolute;
        inset: 0;
        content: "";
        transform: translateX(-100%);
        background: linear-gradient(90deg, transparent, rgb(255 255 255 / 85%), transparent);
        animation: operation-log-shimmer 1.5s ease-in-out infinite;
    }

    .operation-log-skeleton-heading {
        width: 30%;
        height: 14px;
        margin-bottom: 18px;
    }

    .operation-log-skeleton-table {
        display: grid;
        gap: 12px;
    }

    .operation-log-skeleton-row {
        display: grid;
        grid-template-columns: 90px 170px 70px minmax(120px, 1fr) minmax(120px, 1fr);
        gap: 12px;
    }

    .operation-log-skeleton-line {
        height: 13px;
    }

    .operation-log-loading-label {
        margin-top: 18px;
        color: #64748b;
        font-size: 12px;
        text-align: center;
    }

    .operation-log-filter-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(150px, 1fr)) auto;
        align-items: end;
        gap: 14px;
    }

    .operation-log-field label {
        display: block;
        margin-bottom: 6px;
        color: #475569;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: .04em;
        text-transform: uppercase;
    }

    .operation-log-field input,
    .operation-log-field select {
        width: 100%;
        min-height: 38px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        padding: 8px 10px;
        background: #fff;
        color: #0f172a;
        font: inherit;
        font-size: 13px;
    }

    .operation-log-table-wrap {
        width: 100%;
        min-width: 0;
        max-width: 100%;
        overflow-x: auto;
    }

    .operation-log-table {
        min-width: 1100px;
        width: 100%;
        border-collapse: collapse;
        font-size: 12px;
    }

    .operation-log-table th {
        padding: 11px 10px;
        border-bottom: 1px solid #cbd5e1;
        background: #f8fafc;
        color: #334155;
        font-size: 10px;
        letter-spacing: .04em;
        text-align: left;
        text-transform: uppercase;
        white-space: nowrap;
    }

    .operation-log-table td {
        padding: 10px;
        border-bottom: 1px solid #e2e8f0;
        vertical-align: top;
    }

    .operation-log-table tr:last-child td {
        border-bottom: 0;
    }

    .operation-log-table tbody tr {
        transition: background-color .15s ease;
    }

    .operation-log-table tbody tr:hover {
        background: #f8fafc;
    }

    .operation-log-detail {
        min-width: 300px;
        max-width: 760px;
        margin: 0;
        overflow-wrap: anywhere;
        white-space: pre-wrap;
        font: inherit;
        line-height: 1.5;
    }

    .operation-log-badge {
        display: inline-block;
        border-radius: 999px;
        padding: 3px 8px;
        font-size: 10px;
        font-weight: 700;
    }

    .operation-log-badge.error,
    .operation-log-badge.fatal {
        background: #fee2e2;
        color: #b91c1c;
    }

    .operation-log-badge.warn {
        background: #fef3c7;
        color: #a16207;
    }

    .operation-log-badge.info,
    .operation-log-badge.debug {
        background: #dbeafe;
        color: #1d4ed8;
    }

    .operation-log-flash {
        margin-bottom: 16px;
        border: 1px solid #86efac;
        border-radius: 7px;
        padding: 11px 14px;
        background: #f0fdf4;
        color: #166534;
        font-size: 13px;
    }

    .operation-log-error {
        margin-top: 6px;
        color: #b91c1c;
        font-size: 12px;
    }

    .operation-log-empty {
        padding: 36px 16px !important;
        color: #64748b;
        text-align: center;
    }

    .operation-log-empty-hint {
        display: block;
        margin-top: 8px;
        font-size: 12px;
    }

    .operation-log-pagination {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-top: 16px;
    }

    .operation-log-page-summary {
        color: #64748b;
        font-size: 12px;
    }

    .operation-log-page-links {
        display: flex;
        flex-wrap: wrap;
        gap: 5px;
    }

    .operation-log-page-link {
        display: inline-flex;
        min-width: 36px;
        min-height: 34px;
        align-items: center;
        justify-content: center;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        padding: 6px 10px;
        background: #fff;
        color: #334155;
        font-size: 12px;
        text-decoration: none;
    }

    .operation-log-page-link:hover,
    .operation-log-page-link.current {
        border-color: #4f46e5;
        background: #4f46e5;
        color: #fff;
    }

    .operation-log-page-link.disabled {
        background: #f1f5f9;
        color: #94a3b8;
    }

    @media (prefers-reduced-motion: reduce) {
        .operation-log-button,
        .operation-log-table tbody tr,
        .operation-log-skeleton-heading::after,
        .operation-log-skeleton-line::after {
            animation: none;
            transition: none;
        }
    }

    @media (max-width: 1450px) {
        .operation-log-filter-grid {
            grid-template-columns: repeat(2, minmax(160px, 1fr));
        }

        .operation-log-filter-actions {
            grid-column: 1 / -1;
            justify-content: flex-end;
        }
    }

    @media (max-width: 650px) {
        .operation-log-page {
            padding: 12px;
        }

        .operation-log-filter-grid {
            grid-template-columns: 1fr;
        }

        .operation-log-actions,
        .operation-log-filter-actions {
            width: 100%;
        }

        .operation-log-actions .operation-log-button,
        .operation-log-filter-actions .operation-log-button {
            flex: 1;
        }

        .operation-log-skeleton-row {
            grid-template-columns: 44px 85px 40px minmax(64px, 1fr) minmax(64px, 1fr);
            gap: 6px;
        }
    }
</style>
