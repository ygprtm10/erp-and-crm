<!DOCTYPE html>
<!-- Zero-PHP print-ready PDF summary for the Kledo-style tenant Dashboard -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <title>Ringkasan Beranda Keuangan - {{ $companyName }}</title>
        <style>
            * {
                box-sizing: border-box;
            }
            body {
                font-family: DejaVu Sans, sans-serif;
                font-size: 9.5px;
                color: #0f172a;
                margin: 22px;
                line-height: 1.45;
            }
            .header {
                border-bottom: 2px solid #18181b;
                padding-bottom: 10px;
                margin-bottom: 14px;
            }
            .company-logo {
                display: block;
                max-height: 44px;
                max-width: 150px;
                margin-bottom: 6px;
            }
            .company-name {
                font-size: 14px;
                font-weight: 700;
                margin: 0;
                color: #09090b;
            }
            .report-title {
                font-size: 11.5px;
                font-weight: 700;
                margin: 3px 0 2px 0;
                color: #1d4ed8;
            }
            .meta-row {
                font-size: 8.5px;
                color: #52525b;
                margin: 0;
            }
            .kpi-table {
                width: 100%;
                border-collapse: separate;
                border-spacing: 6px 0;
                margin: 0 -6px 14px -6px;
            }
            .kpi-cell {
                width: 25%;
                border: 1px solid #e4e4e7;
                background-color: #fafafa;
                padding: 8px 10px;
                vertical-align: top;
            }
            .kpi-label {
                font-size: 8px;
                text-transform: uppercase;
                color: #71717a;
                font-weight: 700;
                margin: 0 0 4px 0;
            }
            .kpi-value {
                font-size: 11px;
                font-weight: 700;
                color: #09090b;
                margin: 0 0 3px 0;
            }
            .kpi-sub {
                font-size: 8px;
                color: #52525b;
                margin: 0;
            }
            .text-positive {
                color: #15803d;
            }
            .text-negative {
                color: #b91c1c;
            }
            .section {
                margin-bottom: 14px;
            }
            .section-heading {
                font-size: 10.5px;
                font-weight: 700;
                color: #09090b;
                margin: 0 0 6px 0;
                padding-bottom: 3px;
                border-bottom: 1px solid #e4e4e7;
            }
            .two-col {
                width: 100%;
                border-collapse: separate;
                border-spacing: 8px 0;
                margin: 0 -8px;
            }
            .two-col td.card {
                width: 50%;
                border: 1px solid #e4e4e7;
                padding: 8px 10px;
                vertical-align: top;
            }
            .card-title {
                font-size: 9.5px;
                font-weight: 700;
                margin: 0 0 4px 0;
                color: #18181b;
            }
            .card-big {
                font-size: 12px;
                font-weight: 700;
                margin: 0 0 6px 0;
                color: #09090b;
            }
            table.data {
                width: 100%;
                border-collapse: collapse;
            }
            table.data th {
                background-color: #f4f4f5;
                color: #3f3f46;
                font-size: 8.5px;
                font-weight: 700;
                text-transform: uppercase;
                padding: 5px 7px;
                border-bottom: 1px solid #d4d4d8;
                text-align: left;
            }
            table.data td {
                padding: 4.5px 7px;
                border-bottom: 1px solid #e4e4e7;
                vertical-align: top;
            }
            .text-right {
                text-align: right;
                white-space: nowrap;
            }
            .bold {
                font-weight: 700;
            }
            .footer {
                margin-top: 16px;
                padding-top: 6px;
                border-top: 1px solid #e4e4e7;
                font-size: 8px;
                color: #71717a;
            }
        </style>
    </head>
    <body>
        <!-- Document header with tenant logo and active filter metadata -->
        <div class="header">
            @if (! empty($companyLogoDataUri))
                <img src="{{ $companyLogoDataUri }}" alt="{{ $companyName }}" class="company-logo" />
            @endif
            <p class="company-name">{{ $companyName }}</p>
            <p class="report-title">Ringkasan Beranda Keuangan</p>
            <p class="meta-row">{{ $filterSummary }}</p>
        </div>

        <!-- Executive 4 KPI summary cards -->
        <table class="kpi-table">
            <tr>
                <td class="kpi-cell">
                    <p class="kpi-label">Total Kas &amp; Bank</p>
                    <p class="kpi-value {{ $kpi['cash_bank']['is_negative'] ? 'text-negative' : '' }}">
                        {{ $kpi['cash_bank']['formatted'] }}
                    </p>
                    <p class="kpi-sub">{{ $kpi['cash_bank']['description'] }}</p>
                </td>
                <td class="kpi-cell">
                    <p class="kpi-label">Total Penjualan</p>
                    <p class="kpi-value">{{ $kpi['sales']['formatted'] }}</p>
                    <p class="kpi-sub">{{ $kpi['sales']['delta_label'] }}</p>
                </td>
                <td class="kpi-cell">
                    <p class="kpi-label">Total Biaya &amp; Pembelian</p>
                    <p class="kpi-value">{{ $kpi['expenses']['formatted'] }}</p>
                    <p class="kpi-sub">{{ $kpi['expenses']['delta_label'] }}</p>
                </td>
                <td class="kpi-cell">
                    <p class="kpi-label">Estimasi Laba Bersih</p>
                    <p class="kpi-value {{ $kpi['net_profit']['is_positive'] ? 'text-positive' : 'text-negative' }}">
                        {{ $kpi['net_profit']['formatted'] }}
                    </p>
                    <p class="kpi-sub">{{ $kpi['net_profit']['margin_label'] }}</p>
                </td>
            </tr>
        </table>

        <!-- Accounts Receivable and Accounts Payable summary cards -->
        <div class="section">
            <h3 class="section-heading">Ringkasan Piutang &amp; Utang</h3>
            <table class="two-col">
                <tr>
                    <td class="card">
                        <p class="card-title">Tagihan yang Perlu Diterima (Piutang)</p>
                        <p class="card-big">{{ $arAp['receivable']['formatted_total'] }}</p>
                        <table class="data">
                            <tr>
                                <td>Belum Jatuh Tempo ({{ $arAp['receivable']['unmatured_count'] }})</td>
                                <td class="text-right">{{ $arAp['receivable']['formatted_unmatured'] }}</td>
                            </tr>
                            <tr>
                                <td>Jatuh Tempo / Overdue ({{ $arAp['receivable']['overdue_count'] }})</td>
                                <td class="text-right text-negative">{{ $arAp['receivable']['formatted_overdue'] }}</td>
                            </tr>
                            <tr>
                                <td>Lunas Periode Ini ({{ $arAp['receivable']['paid_in_period_count'] }})</td>
                                <td class="text-right text-positive">{{ $arAp['receivable']['formatted_paid_in_period'] }}</td>
                            </tr>
                        </table>
                    </td>
                    <td class="card">
                        <p class="card-title">Tagihan yang Perlu Dibayar (Utang)</p>
                        <p class="card-big">{{ $arAp['payable']['formatted_total'] }}</p>
                        <table class="data">
                            <tr>
                                <td>Belum Jatuh Tempo ({{ $arAp['payable']['unmatured_count'] }})</td>
                                <td class="text-right">{{ $arAp['payable']['formatted_unmatured'] }}</td>
                            </tr>
                            <tr>
                                <td>Jatuh Tempo / Overdue ({{ $arAp['payable']['overdue_count'] }})</td>
                                <td class="text-right text-negative">{{ $arAp['payable']['formatted_overdue'] }}</td>
                            </tr>
                            <tr>
                                <td>Lunas Periode Ini ({{ $arAp['payable']['paid_in_period_count'] }})</td>
                                <td class="text-right text-positive">{{ $arAp['payable']['formatted_paid_in_period'] }}</td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Cash flow summary section -->
        <div class="section">
            <h3 class="section-heading">Ringkasan Arus Kas ({{ $cashFlow['period_description'] }})</h3>
            <table class="data">
                <thead>
                    <tr>
                        <th>Total Kas Masuk</th>
                        <th>Total Kas Keluar</th>
                        <th class="text-right">Arus Kas Bersih</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="text-positive bold">{{ $cashFlow['formatted_total_in'] }}</td>
                        <td class="text-negative bold">{{ $cashFlow['formatted_total_out'] }}</td>
                        <td class="text-right bold {{ $cashFlow['is_net_positive'] ? 'text-positive' : 'text-negative' }}">
                            {{ $cashFlow['formatted_net_cash_flow'] }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Cash & Bank accounts breakdown (when accounting module is active) -->
        @if ($cashBank['enabled'] && count($cashBank['accounts']) > 0)
            <div class="section">
                <h3 class="section-heading">Saldo Rekening Kas &amp; Bank</h3>
                <table class="data">
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Nama Rekening</th>
                            <th class="text-right">Saldo</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($cashBank['accounts'] as $account)
                            <tr>
                                <td>{{ $account['code'] }}</td>
                                <td>{{ $account['name'] }}</td>
                                <td class="text-right {{ $account['is_negative'] ? 'text-negative' : '' }}">
                                    {{ $account['formatted_balance'] }}
                                </td>
                            </tr>
                        @endforeach
                        <tr>
                            <td colspan="2" class="bold">Total Kas &amp; Bank</td>
                            <td class="text-right bold">{{ $cashBank['formatted_total_balance'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        @endif

        <!-- Division or Expense breakdown section -->
        @if (count($division['items']) > 0)
            <div class="section">
                <h3 class="section-heading">{{ $division['heading'] }}</h3>
                <table class="data">
                    <thead>
                        <tr>
                            <th>Kategori / Divisi</th>
                            <th class="text-right">Porsi</th>
                            <th class="text-right">Nominal</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($division['items'] as $item)
                            <tr>
                                <td>{{ $item['label'] }}</td>
                                <td class="text-right">{{ $item['share_percent'] }}%</td>
                                <td class="text-right">{{ $item['formatted_amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <!-- Watchlist accounts table (when accounting module is active) -->
        @if ($watchlist['enabled'] && count($watchlist['rows']) > 0)
            <div class="section">
                <h3 class="section-heading">Akun Pantauan (Watchlist Account)</h3>
                <table class="data">
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Nama Akun</th>
                            <th>Kategori</th>
                            <th class="text-right">Periode Terpilih</th>
                            <th class="text-right">{{ $watchlist['ytd_label'] }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($watchlist['rows'] as $row)
                            <tr>
                                <td>{{ $row['code'] }}</td>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['category_label'] }}</td>
                                <td class="text-right">{{ $row['formatted_period_amount'] }}</td>
                                <td class="text-right bold">{{ $row['formatted_ytd_amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <!-- Print audit footer -->
        <div class="footer">
            Dicetak pada {{ $generatedAtLabel }} • {{ $companyName }} • Ringkasan Beranda Keuangan.
        </div>
    </body>
</html>
