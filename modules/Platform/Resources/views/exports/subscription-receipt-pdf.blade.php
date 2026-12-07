<!-- Formal SaaS subscription payment receipt PDF rendered via Dompdf (Zero PHP in Blade) -->
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Kwitansi {{ $order_number }}</title>
    <style>
        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 11px;
            color: #1f2937;
            margin: 0;
            padding: 24px;
            line-height: 1.5;
        }
        .header {
            border-bottom: 2px solid #111827;
            padding-bottom: 14px;
            margin-bottom: 18px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .brand {
            font-size: 18px;
            font-weight: bold;
            color: #111827;
        }
        .muted {
            color: #6b7280;
            font-size: 10px;
        }
        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .badge-paid {
            background-color: #dcfce7;
            color: #166534;
        }
        .badge-other {
            background-color: #fef3c7;
            color: #92400e;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        .meta-table td {
            padding: 4px 0;
            vertical-align: top;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .items-table th {
            background-color: #f3f4f6;
            text-align: left;
            padding: 8px 10px;
            border: 1px solid #d1d5db;
            font-size: 10px;
            text-transform: uppercase;
        }
        .items-table td {
            padding: 8px 10px;
            border: 1px solid #d1d5db;
        }
        .text-right {
            text-align: right;
        }
        .summary-table {
            width: 55%;
            margin-left: auto;
            border-collapse: collapse;
        }
        .summary-table td {
            padding: 5px 8px;
            border-bottom: 1px solid #e5e7eb;
        }
        .summary-total td {
            font-weight: bold;
            font-size: 13px;
            border-top: 2px solid #111827;
            border-bottom: 2px solid #111827;
            background-color: #f9fafb;
        }
        .discount {
            color: #15803d;
        }
        .footer {
            margin-top: 32px;
            border-top: 1px solid #e5e7eb;
            padding-top: 10px;
            font-size: 9px;
            color: #6b7280;
            text-align: center;
        }
    </style>
</head>
<body>
    <!-- Receipt header with platform identity and invoice status badge -->
    <div class="header">
        <table class="header-table">
            <tr>
                <td>
                    @if (! empty($platform_logo_data_uri))
                        <img
                            src="{{ $platform_logo_data_uri }}"
                            alt="{{ $brand_name }}"
                            style="display: block; max-height: 36px; max-width: 160px; object-fit: contain; margin-bottom: 4px;"
                        />
                    @endif
                    <div class="brand">{{ $brand_name }}</div>
                    <div class="muted">{{ $support_email }} &bull; {{ $office_address }}</div>
                </td>
                <td class="text-right">
                    <div style="font-size: 15px; font-weight: bold;">KWITANSI LANGGANAN SAAS</div>
                    <div style="font-family: monospace; font-size: 12px; margin-top: 2px;">{{ $order_number }}</div>
                    <div style="margin-top: 6px;">
                        <span class="badge {{ $is_paid ? 'badge-paid' : 'badge-other' }}">{{ $status_label }}</span>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <!-- Customer and payment metadata -->
    <table class="meta-table">
        <tr>
            <td style="width: 50%;">
                <div class="muted">DITAGIHKAN KEPADA</div>
                <div style="font-weight: bold; font-size: 12px;">{{ $company_name }}</div>
                <div class="muted">Slug Workspace: {{ $company_slug }}</div>
            </td>
            <td style="width: 50%;" class="text-right">
                <div><span class="muted">Tanggal Tagihan:</span> {{ $created_at_label }}</div>
                <div><span class="muted">Tanggal Lunas:</span> {{ $paid_at_label }}</div>
                <div><span class="muted">Metode Bayar:</span> {{ $payment_method_label }}</div>
            </td>
        </tr>
    </table>

    <!-- Purchased subscription item table -->
    <table class="items-table">
        <thead>
            <tr>
                <th>Deskripsi Langganan</th>
                <th>Siklus</th>
                <th class="text-right">Nominal</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $item_label }}</td>
                <td>{{ $cycle_label }}</td>
                <td class="text-right">{{ $base_amount_formatted }}</td>
            </tr>
        </tbody>
    </table>

    <!-- Pre-computed bcmath discount and grand total summary -->
    <table class="summary-table">
        <tr>
            <td>Harga Dasar</td>
            <td class="text-right">{{ $base_amount_formatted }}</td>
        </tr>
        @if ($has_bundle_discount)
            <tr class="discount">
                <td>Diskon Promo Paket</td>
                <td class="text-right">-{{ $bundle_discount_formatted }}</td>
            </tr>
        @endif
        @if ($has_promo_discount)
            <tr class="discount">
                <td>Diskon Kode Promo ({{ $promo_code_label }})</td>
                <td class="text-right">-{{ $promo_discount_formatted }}</td>
            </tr>
        @endif
        <tr class="summary-total">
            <td>TOTAL PEMBAYARAN</td>
            <td class="text-right">{{ $total_amount_formatted }}</td>
        </tr>
    </table>

    <!-- Automated receipt footer -->
    <div class="footer">
        Dokumen ini diterbitkan secara otomatis oleh sistem {{ $brand_name }} pada {{ $generated_at_label }} dan sah tanpa tanda tangan basah.
    </div>
</body>
</html>
