<!DOCTYPE html>
<!-- Formal DomPDF Purchase Order template (strictly zero-PHP) -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <title>{{ $document_title }} - {{ $document_number }}</title>
        @include('transaction::print.partials.pdf-styles')
    </head>
    <body>
        <!-- Header with buyer company details and PO reference -->
        <table class="header-table">
            <tr>
                <td style="width: 58%;">
                    @if (! empty($company['logo_data_uri']))
                        <img src="{{ $company['logo_data_uri'] }}" alt="{{ $company['name'] }}" class="company-logo" />
                    @endif
                    <p class="company-name">{{ $company['name'] }}</p>
                    @if ($company['branch_name'])
                        <p class="company-meta">{{ $company['branch_name'] }}</p>
                    @endif
                    <p class="company-meta">{{ $company['address'] }}</p>
                    <p class="company-meta">Telp: {{ $company['phone'] }}</p>
                </td>
                <td style="width: 42%; text-align: right;">
                    <p class="doc-title">{{ $document_title }}</p>
                    <p class="doc-number">{{ $document_number }}</p>
                    <span class="badge badge-{{ $status_tone }}">{{ $status_label }}</span>
                </td>
            </tr>
        </table>

        <!-- Supplier details and PO delivery dates -->
        <table class="meta-table">
            <tr>
                <td style="width: 54%; padding-right: 10px;">
                    <div class="meta-box">
                        <p class="section-label">{{ $party_heading }}</p>
                        <p class="party-name">{{ $party_name }}</p>
                        @if ($party_phone)
                            <p class="party-meta">Telp/WA: {{ $party_phone }}</p>
                        @endif
                        @if ($party_email)
                            <p class="party-meta">Email: {{ $party_email }}</p>
                        @endif
                        @if ($party_address)
                            <p class="party-meta">{{ $party_address }}</p>
                        @endif
                        @if (count($tags) > 0)
                            <div style="margin-top: 6px;">
                                @foreach ($tags as $tagName)
                                    <span class="tag-pill">{{ $tagName }}</span>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </td>
                <td style="width: 46%; padding-left: 10px;">
                    <div class="meta-box">
                        <table class="kv-table">
                            <tr>
                                <td class="kv-label">Tanggal PO</td>
                                <td class="kv-value">{{ $document_date }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">Estimasi Tiba</td>
                                <td class="kv-value">{{ $expected_date }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">Gudang Tujuan</td>
                                <td class="kv-value">{{ $delivery_branch }}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <!-- Ordered items table -->
        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 6%;" class="text-center">No</th>
                    <th style="width: 44%;">Item Barang / Jasa</th>
                    <th style="width: 14%;" class="text-right">Qty</th>
                    <th style="width: 18%;" class="text-right">Harga Beli</th>
                    <th style="width: 18%;" class="text-right">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($items as $item)
                    <tr>
                        <td class="text-center">{{ $item['no'] }}</td>
                        <td>{{ $item['name'] }}</td>
                        <td class="text-right">{{ $item['qty'] }} {{ $item['unit'] }}</td>
                        <td class="text-right">{{ $item['unit_price_formatted'] }}</td>
                        <td class="text-right">{{ $item['subtotal_formatted'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <!-- Delivery notes and PO financial summary -->
        <table class="totals-wrapper">
            <tr>
                <td style="width: 54%; padding-right: 12px;">
                    <div class="info-panel">
                        <p class="section-label">Alamat Pengiriman</p>
                        <p><strong>{{ $delivery_branch }}</strong><br />{{ $delivery_address }}</p>
                    </div>
                    @if ($notes)
                        <div class="info-panel">
                            <p class="section-label">Catatan PO</p>
                            <p>{{ $notes }}</p>
                        </div>
                    @endif
                </td>
                <td style="width: 46%; padding-left: 12px;">
                    <table class="totals-table">
                        <tr>
                            <td>Subtotal</td>
                            <td class="text-right">{{ $subtotal_formatted }}</td>
                        </tr>
                        @if ($has_discount)
                            <tr>
                                <td>Diskon</td>
                                <td class="text-right">-{{ $discount_formatted }}</td>
                            </tr>
                        @endif
                        @if ($has_tax)
                            <tr>
                                <td>Pajak / PPN</td>
                                <td class="text-right">{{ $tax_formatted }}</td>
                            </tr>
                        @endif
                        <tr class="grand-row">
                            <td>Grand Total PO</td>
                            <td class="text-right">{{ $grand_total_formatted }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <!-- Document print timestamp footer -->
        <div class="footer">
            Dicetak pada {{ $generated_at }} &bull; {{ $company['name'] }}
        </div>
    </body>
</html>

