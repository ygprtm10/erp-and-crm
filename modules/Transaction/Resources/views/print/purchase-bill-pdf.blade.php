<!DOCTYPE html>
<!-- Formal DomPDF Purchase Bill template (strictly zero-PHP) -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <title>{{ $document_title }} - {{ $document_number }}</title>
        @include('transaction::print.partials.pdf-styles')
    </head>
    <body>
        <!-- Header with company profile and Purchase Bill identity -->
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

        <!-- Supplier identity and AP billing dates -->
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
                                <td class="kv-label">Tanggal Tagihan</td>
                                <td class="kv-value">{{ $document_date }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">Jatuh Tempo</td>
                                <td class="kv-value">{{ $due_date }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">No. Faktur Supplier</td>
                                <td class="kv-value">{{ $supplier_invoice_number }}</td>
                            </tr>
                            <tr>
                                <td class="kv-label">Referensi PO</td>
                                <td class="kv-value">{{ $po_reference }}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <!-- Billed items table -->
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

        <!-- Notes and Accounts Payable totals -->
        <table class="totals-wrapper">
            <tr>
                <td style="width: 54%; padding-right: 12px;">
                    @if ($notes)
                        <div class="info-panel">
                            <p class="section-label">Catatan</p>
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
                                <td>Pajak / PPN Masukan</td>
                                <td class="text-right">{{ $tax_formatted }}</td>
                            </tr>
                        @endif
                        <tr class="grand-row">
                            <td>Grand Total</td>
                            <td class="text-right">{{ $grand_total_formatted }}</td>
                        </tr>
                        <tr>
                            <td>Sudah Dibayar</td>
                            <td class="text-right">{{ $paid_total_formatted }}</td>
                        </tr>
                        @if ($has_returned_credit)
                            <tr>
                                <td>Potongan Retur Pembelian</td>
                                <td class="text-right">-{{ $returned_credit_formatted }}</td>
                            </tr>
                        @endif
                        <tr class="highlight-row">
                            <td>Sisa Utang</td>
                            <td class="text-right">{{ $remaining_formatted }}</td>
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

