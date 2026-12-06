<!-- Zero-PHP Filament 5 dashboard widget displaying upcoming and overdue sales receivables and supplier payables. -->
<x-filament-widgets::widget>
    <x-filament::section
        heading="Tagihan Segera Jatuh Tempo & Overdue"
        description="Daftar tagihan penjualan (Piutang) dan tagihan pembelian (Utang) yang membutuhkan tindak lanjut segera."
    >
        @if (empty($items))
            <div class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                Semua tagihan penjualan dan pembelian dalam kondisi lunas. Tidak ada tunggakan saat ini.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-gray-700 dark:text-gray-400">
                        <tr>
                            <th class="px-3 py-2.5 font-medium">Jenis</th>
                            <th class="px-3 py-2.5 font-medium">No. Dokumen</th>
                            <th class="px-3 py-2.5 font-medium">Kontak</th>
                            <th class="px-3 py-2.5 font-medium">Jatuh Tempo</th>
                            <th class="px-3 py-2.5 font-medium">Status</th>
                            <th class="px-3 py-2.5 text-right font-medium">Sisa Tagihan</th>
                            <th class="px-3 py-2.5 text-right font-medium">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                        @foreach ($items as $item)
                            <tr class="hover:bg-gray-50 dark:hover:bg-white/5">
                                <td class="whitespace-nowrap px-3 py-2.5">
                                    <x-filament::badge :color="$item['type_color']">
                                        {{ $item['type_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 font-medium text-gray-900 dark:text-white">
                                    {{ $item['document_number'] }}
                                </td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">
                                    {{ $item['contact_name'] }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-gray-600 dark:text-gray-400">
                                    {{ $item['due_date_label'] }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5">
                                    <x-filament::badge :color="$item['status_color']">
                                        {{ $item['status_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right font-semibold tabular-nums text-gray-900 dark:text-white">
                                    {{ $item['formatted_amount'] }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                    <x-filament::link :href="$item['url']" color="primary" size="sm">
                                        Lihat Detail
                                    </x-filament::link>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>

