<!DOCTYPE html>
<!-- Print-ready thermal POS receipt supporting 58mm and 80mm paper widths (strictly zero-PHP) -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />
        <title>Struk {{ $order_number }} - {{ $company['name'] }}</title>
        <style>
            * {
                box-sizing: border-box;
            }
            body {
                margin: 0;
                padding: 16px;
                background-color: #f1f5f9;
                color: #0f172a;
                font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
                font-variant-numeric: tabular-nums;
            }
            .toolbar {
                max-width: 420px;
                margin: 0 auto 14px auto;
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                padding: 10px 12px;
                background-color: #ffffff;
                border: 1px solid #cbd5e1;
                border-radius: 8px;
                font-family: system-ui, -apple-system, sans-serif;
            }
            .toolbar-group {
                display: flex;
                align-items: center;
                gap: 6px;
            }
            .btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 6px 12px;
                border-radius: 6px;
                border: 1px solid #cbd5e1;
                background-color: #ffffff;
                color: #0f172a;
                font-size: 12px;
                font-weight: 600;
                text-decoration: none;
                cursor: pointer;
            }
            .btn-active {
                background-color: #0f172a;
                border-color: #0f172a;
                color: #ffffff;
            }
            .btn-primary {
                background-color: #1d4ed8;
                border-color: #1d4ed8;
                color: #ffffff;
            }
            .receipt {
                margin: 0 auto;
                background-color: #ffffff;
                border: 1px solid #e2e8f0;
                padding: 10px;
                line-height: 1.35;
            }
            .receipt-58 {
                width: 58mm;
                font-size: 10px;
            }
            .receipt-80 {
                width: 80mm;
                font-size: 11px;
            }
            .center {
                text-align: center;
            }
            .store-logo {
                display: block;
                margin: 0 auto 6px auto;
                max-height: 40px;
                max-width: 120px;
                object-fit: contain;
                filter: grayscale(100%) contrast(120%);
            }
            .store-name {
                font-size: 13px;
                font-weight: 700;
                margin: 0 0 2px 0;
            }
            .store-meta {
                margin: 0;
                font-size: 9.5px;
                color: #334155;
            }
            .divider {
                border: none;
                border-top: 1px dashed #64748b;
                margin: 7px 0;
            }
            .row {
                display: flex;
                justify-content: space-between;
                gap: 6px;
                margin: 2px 0;
            }
            .row-strong {
                font-weight: 700;
                font-size: 12px;
            }
            .item-block {
                margin-bottom: 5px;
            }
            .item-name {
                font-weight: 600;
                word-break: break-word;
            }
            .item-detail {
                display: flex;
                justify-content: space-between;
                color: #334155;
            }
            .footer-note {
                margin-top: 8px;
                text-align: center;
                font-size: 9.5px;
                color: #334155;
            }
            @media print {
                @page {
                    size: {{ $width_mm }}mm auto;
                    margin: 0;
                }
                body {
                    padding: 0;
                    background-color: #ffffff;
                }
                .toolbar {
                    display: none !important;
                }
                .receipt {
                    border: none;
                    margin: 0;
                    padding: 3mm;
                }
            }
        </style>
    </head>
    <body data-autoprint="{{ $auto_print ? '1' : '0' }}">
        <!-- Print controls and paper width selector hidden automatically in print media -->
        <div class="toolbar">
            <div class="toolbar-group">
                <a href="{{ $url_58mm }}" class="btn {{ $is_58mm ? 'btn-active' : '' }}">58mm</a>
                <a href="{{ $url_80mm }}" class="btn {{ $is_80mm ? 'btn-active' : '' }}">80mm</a>
            </div>
            <div class="toolbar-group">
                <button type="button" class="btn btn-primary" onclick="window.print()">Cetak Struk</button>
            </div>
        </div>

        <!-- Thermal receipt ticket body -->
        <main class="receipt receipt-{{ $width_mm }}">
            <!-- Merchant and branch header -->
            <div class="center">
                @if (! empty($company['logo_data_uri']))
                    <img src="{{ $company['logo_data_uri'] }}" alt="{{ $company['name'] }}" class="store-logo" />
                @endif
                <p class="store-name">{{ $company['name'] }}</p>
                @if ($company['branch_name'])
                    <p class="store-meta">{{ $company['branch_name'] }}</p>
                @endif
                <p class="store-meta">{{ $company['address'] }}</p>
                <p class="store-meta">Telp: {{ $company['phone'] }}</p>
            </div>

            <hr class="divider" />

            <!-- Transaction metadata -->
            <div class="row">
                <span>No.</span>
                <span>{{ $order_number }}</span>
            </div>
            <div class="row">
                <span>Tgl</span>
                <span>{{ $transaction_date }}</span>
            </div>
            <div class="row">
                <span>Kasir</span>
                <span>{{ $cashier_name }}</span>
            </div>
            <div class="row">
                <span>Plgn</span>
                <span>{{ $customer_name }}</span>
            </div>

            <hr class="divider" />

            <!-- Purchased item lines -->
            @foreach ($items as $item)
                <div class="item-block">
                    <div class="item-name">{{ $item['name'] }}</div>
                    <div class="item-detail">
                        <span>{{ $item['qty_unit'] }} &times; {{ $item['unit_price_formatted'] }}</span>
                        <span>{{ $item['subtotal_formatted'] }}</span>
                    </div>
                </div>
            @endforeach

            <hr class="divider" />

            <!-- Totals and payment settlement breakdown -->
            <div class="row">
                <span>Subtotal</span>
                <span>{{ $subtotal_formatted }}</span>
            </div>
            @if ($has_discount)
                <div class="row">
                    <span>Diskon</span>
                    <span>-{{ $discount_formatted }}</span>
                </div>
            @endif
            @if ($has_tax)
                <div class="row">
                    <span>Pajak</span>
                    <span>{{ $tax_formatted }}</span>
                </div>
            @endif
            <div class="row row-strong">
                <span>TOTAL</span>
                <span>{{ $grand_total_formatted }}</span>
            </div>

            <hr class="divider" />

            <div class="row">
                <span>Bayar ({{ $payment_method_label }})</span>
                <span>{{ $paid_formatted }}</span>
            </div>
            <div class="row">
                <span>Kembali</span>
                <span>{{ $change_formatted }}</span>
            </div>

            <hr class="divider" />

            <!-- Store footer message -->
            <p class="footer-note">{{ $footer_note }}</p>
        </main>

        <!-- Optional auto-print trigger driven solely by server-rendered data attribute -->
        <script>
            if (document.body.dataset.autoprint === '1') {
                window.addEventListener('load', function () {
                    window.print();
                });
            }
        </script>
    </body>
</html>

