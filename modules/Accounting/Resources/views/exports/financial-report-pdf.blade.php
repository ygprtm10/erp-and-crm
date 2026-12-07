<!DOCTYPE html>
<!-- Formal print-ready PDF template for Accounting financial statements (strictly zero-PHP) -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <title>{{ $report_title }} - {{ $company_name }}</title>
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
            .header {
                border-bottom: 2px solid #1e293b;
                padding-bottom: 10px;
                margin-bottom: 16px;
            }
            .company-logo {
                display: block;
                max-height: 48px;
                max-width: 160px;
                object-fit: contain;
                margin: 0 0 6px 0;
            }
            .company-name {
                font-size: 14px;
                font-weight: 700;
                margin: 0;
                color: #020617;
            }
            .report-title {
                font-size: 12px;
                font-weight: 700;
                margin: 4px 0 2px 0;
                color: #1d4ed8;
            }
            .meta-row {
                font-size: 9px;
                color: #475569;
                margin: 0;
            }
            .status-pill {
                display: inline-block;
                margin-top: 6px;
                padding: 2px 8px;
                border-radius: 4px;
                font-size: 9px;
                font-weight: 700;
            }
            .status-ok {
                background-color: #dcfce7;
                color: #166534;
                border: 1px solid #86efac;
            }
            .status-warn {
                background-color: #fee2e2;
                color: #991b1b;
                border: 1px solid #fca5a5;
            }
            .section {
                margin-bottom: 16px;
            }
            .section-heading {
                font-size: 11px;
                font-weight: 700;
                margin: 0 0 6px 0;
                color: #0f172a;
            }
            table {
                width: 100%;
                border-collapse: collapse;
                margin-bottom: 6px;
            }
            th {
                background-color: #f1f5f9;
                color: #334155;
                font-size: 9px;
                font-weight: 700;
                text-transform: uppercase;
                padding: 6px 8px;
                border-bottom: 1px solid #cbd5e1;
                text-align: left;
            }
            td {
                padding: 5px 8px;
                border-bottom: 1px solid #e2e8f0;
                vertical-align: top;
            }
            .text-right {
                text-align: right;
                white-space: nowrap;
            }
            .total-row td {
                background-color: #f8fafc;
                border-top: 1.5px solid #64748b;
                border-bottom: 1.5px solid #64748b;
                font-weight: 700;
            }
            .summary-box {
                margin-top: 14px;
                border: 1px solid #cbd5e1;
                background-color: #f8fafc;
                padding: 8px 12px;
            }
            .summary-table {
                width: 100%;
                border-collapse: collapse;
                margin: 0;
            }
            .summary-table td {
                border: none;
                padding: 3px 0;
                font-weight: 700;
            }
            .footer {
                margin-top: 18px;
                font-size: 8px;
                color: #64748b;
                border-top: 1px solid #e2e8f0;
                padding-top: 6px;
            }
        </style>
    </head>
    <body>
        <!-- Document header with company identity and period metadata -->
        <div class="header">
            @if (! empty($company_logo_data_uri))
                <img src="{{ $company_logo_data_uri }}" alt="{{ $company_name }}" class="company-logo" />
            @endif
            <p class="company-name">{{ $company_name }}</p>
            <p class="report-title">{{ $report_title }}</p>
            <p class="meta-row">{{ $period_label }}</p>
            @if ($status_badge_label)
                <span class="status-pill {{ $status_is_positive ? 'status-ok' : 'status-warn' }}">
                    {{ $status_badge_label }}
                </span>
            @endif
        </div>

        <!-- Report sections table loop -->
        @foreach ($sections as $section)
            <div class="section">
                <h3 class="section-heading">{{ $section['heading'] }}</h3>
                <table>
                    <thead>
                        <tr>
                            @foreach ($section['columns'] as $colIndex => $columnLabel)
                                <th class="{{ $colIndex >= $section['right_align_from'] ? 'text-right' : '' }}">
                                    {{ $columnLabel }}
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($section['rows'] as $row)
                            <tr>
                                @foreach ($row as $colIndex => $cellValue)
                                    <td class="{{ $colIndex >= $section['right_align_from'] ? 'text-right' : '' }}">
                                        {{ $cellValue }}
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ count($section['columns']) }}">Tidak ada mutasi jurnal pada periode ini.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($section['total_row'] !== null)
                        <tfoot>
                            <tr class="total-row">
                                @foreach ($section['total_row'] as $colIndex => $totalCell)
                                    <td class="{{ $colIndex >= $section['right_align_from'] ? 'text-right' : '' }}">
                                        {{ $totalCell }}
                                    </td>
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        @endforeach

        <!-- Final summary totals block -->
        @if (count($summary_rows) > 0)
            <div class="summary-box">
                <table class="summary-table">
                    <tbody>
                        @foreach ($summary_rows as $summary)
                            <tr>
                                <td>{{ $summary['label'] }}</td>
                                <td class="text-right">{{ $summary['value'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <!-- Print audit footer -->
        <div class="footer">
            Dicetak pada {{ $generated_at_label }} — Laporan Akuntansi Double-Entry (Jurnal Posted).
        </div>
    </body>
</html>

