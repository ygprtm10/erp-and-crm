<!-- Shared DomPDF-safe base stylesheet for formal business documents (strictly zero-PHP) -->
<style>
    * {
        box-sizing: border-box;
    }
    body {
        font-family: DejaVu Sans, sans-serif;
        font-size: 10px;
        color: #0f172a;
        margin: 24px;
        line-height: 1.45;
    }
    .header-table {
        width: 100%;
        border-collapse: collapse;
        border-bottom: 2px solid #0f172a;
        margin-bottom: 16px;
    }
    .header-table td {
        padding: 0 0 10px 0;
        border: none;
        vertical-align: top;
    }
    .company-logo {
        display: block;
        max-height: 48px;
        max-width: 160px;
        object-fit: contain;
        margin: 0 0 6px 0;
    }
    .company-name {
        font-size: 15px;
        font-weight: 700;
        color: #020617;
        margin: 0 0 3px 0;
    }
    .company-meta {
        font-size: 9px;
        color: #475569;
        margin: 0;
    }
    .doc-title {
        font-size: 13px;
        font-weight: 700;
        color: #1e3a8a;
        margin: 0 0 4px 0;
        text-align: right;
    }
    .doc-number {
        font-size: 11px;
        font-weight: 700;
        color: #0f172a;
        margin: 0 0 6px 0;
        text-align: right;
    }
    .badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 3px;
        font-size: 8.5px;
        font-weight: 700;
        text-transform: uppercase;
    }
    .badge-success {
        background-color: #dcfce7;
        color: #166534;
        border: 1px solid #86efac;
    }
    .badge-warning {
        background-color: #fef3c7;
        color: #92400e;
        border: 1px solid #fcd34d;
    }
    .badge-danger {
        background-color: #fee2e2;
        color: #991b1b;
        border: 1px solid #fca5a5;
    }
    .badge-info {
        background-color: #dbeafe;
        color: #1e40af;
        border: 1px solid #93c5fd;
    }
    .badge-neutral {
        background-color: #f1f5f9;
        color: #334155;
        border: 1px solid #cbd5e1;
    }
    .meta-table {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 16px;
    }
    .meta-table td {
        border: none;
        vertical-align: top;
        padding: 2px 0;
    }
    .meta-box {
        background-color: #f8fafc;
        border: 1px solid #e2e8f0;
        padding: 8px 10px;
    }
    .section-label {
        font-size: 8.5px;
        font-weight: 700;
        text-transform: uppercase;
        color: #64748b;
        margin: 0 0 4px 0;
    }
    .party-name {
        font-size: 11px;
        font-weight: 700;
        color: #0f172a;
        margin: 0 0 2px 0;
    }
    .party-meta {
        font-size: 9px;
        color: #475569;
        margin: 0;
    }
    .kv-table {
        width: 100%;
        border-collapse: collapse;
    }
    .kv-table td {
        padding: 2px 4px;
        font-size: 9.5px;
        border: none;
    }
    .kv-label {
        color: #64748b;
        width: 46%;
    }
    .kv-value {
        color: #0f172a;
        font-weight: 700;
        text-align: right;
    }
    .tag-pill {
        display: inline-block;
        padding: 1px 6px;
        margin-right: 4px;
        margin-top: 2px;
        background-color: #f1f5f9;
        border: 1px solid #cbd5e1;
        border-radius: 3px;
        font-size: 8px;
        color: #334155;
    }
    .items-table {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 14px;
    }
    .items-table th {
        background-color: #f1f5f9;
        color: #334155;
        font-size: 8.5px;
        font-weight: 700;
        text-transform: uppercase;
        padding: 6px 8px;
        border-top: 1px solid #cbd5e1;
        border-bottom: 1px solid #cbd5e1;
        text-align: left;
    }
    .items-table td {
        padding: 6px 8px;
        border-bottom: 1px solid #e2e8f0;
        vertical-align: top;
    }
    .text-right {
        text-align: right;
        white-space: nowrap;
    }
    .text-center {
        text-align: center;
    }
    .totals-wrapper {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 14px;
    }
    .totals-wrapper td {
        border: none;
        vertical-align: top;
    }
    .totals-table {
        width: 100%;
        border-collapse: collapse;
    }
    .totals-table td {
        padding: 4px 6px;
        font-size: 9.5px;
        border-bottom: 1px solid #e2e8f0;
    }
    .totals-table .grand-row td {
        background-color: #f8fafc;
        border-top: 1.5px solid #334155;
        border-bottom: 1.5px solid #334155;
        font-size: 11px;
        font-weight: 700;
        color: #020617;
    }
    .totals-table .highlight-row td {
        background-color: #fef3c7;
        font-weight: 700;
        color: #92400e;
    }
    .info-panel {
        border: 1px solid #e2e8f0;
        background-color: #f8fafc;
        padding: 8px 10px;
        margin-bottom: 12px;
    }
    .info-panel p {
        margin: 2px 0;
        font-size: 9px;
        color: #334155;
    }
    .footer {
        margin-top: 18px;
        padding-top: 8px;
        border-top: 1px solid #e2e8f0;
        font-size: 8px;
        color: #64748b;
    }
</style>

