<!DOCTYPE html>
<!-- Formal DomPDF Sales Quotation template (strictly zero-PHP) -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <title>{{ $document_title }} - {{ $document_number }}</title>
        @include('transaction::print.partials.pdf-styles')
    </head>
    <body>
        <!-- Header with company identity and quotation reference -->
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

        <!-- Customer information and quotation validity dates -->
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
                                <td class="kv-label">Tanggal Penawaran</td>
                                <td class="kv-value">{{ $document_date }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">Berlaku Hingga</td>
                                <td class="kv-value">{{ $valid_until }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">Mata Uang</td>
                                <td class="kv-value">{{ $company['currency'] }}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <!-- Quoted items table -->
        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 6%;" class="text-center">No</th>
                    <th style="width: 44%;">Deskripsi Produk / Jasa</th>
                    <th style="width: 14%;" class="text-right">Qty</th>
                    <th style="width: 18%;" class="text-right">Harga Satuan</th>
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

        <!-- Terms and summary totals -->
        <table class="totals-wrapper">
            <tr>
                <td style="width: 54%; padding-right: 12px;">
                    @if ($notes)
                        <div class="info-panel">
                            <p class="section-label">Catatan Penawaran</p>
                            <p>{{ $notes }}</p>
                        </div>
                    @endif
                    @if ($terms)
                        <div class="info-panel">
                            <p class="section-label">Syarat &amp; Ketentuan</p>
                            <p>{{ $terms }}</p>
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
                                <td>Pajak</td>
                                <td class="text-right">{{ $tax_formatted }}</td>
                            </tr>
                        @endif
                        <tr class="grand-row">
                            <td>Total Penawaran</td>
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

