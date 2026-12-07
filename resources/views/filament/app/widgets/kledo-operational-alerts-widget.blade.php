<x-filament-widgets::widget>
    <!-- Zero-PHP Filament 5 widget combining nearest due/overdue bills with optional low-stock alerts -->
    <!-- Responsive 2-column grid when Inventory module is active; full-width single panel otherwise -->
    <div class="grid grid-cols-1 gap-6 {{ $hasInventory ? 'lg:grid-cols-2' : '' }}">
        <!-- Upcoming and overdue receivables/payables table -->
        <x-filament::section
            heading="Tagihan Jatuh Tempo Terdekat"
            description="Daftar 5 tagihan penjualan & pembelian yang paling mendesak."
            icon="heroicon-o-bell-alert"
            class="h-full"
        >
            <x-slot name="afterHeader">
                @if ($overdueCount > 0)
                    <x-filament::badge color="danger" size="sm" class="tabular-nums">
                        {{ $overdueCount }} terlambat
                    </x-filament::badge>
                @else
                    <x-filament::badge color="success" size="sm">
                        Terkendali
                    </x-filament::badge>
                @endif
            </x-slot>

            @if (count($upcomingBills) === 0)
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Tidak ada tagihan piutang atau utang terbuka pada filter yang dipilih.
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                    Dokumen
                                </th>
                                <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                    Jatuh Tempo
                                </th>
                                <th class="px-3 py-2 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                    Sisa
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($upcomingBills as $bill)
                                <tr class="transition hover:bg-gray-50/70 dark:hover:bg-white/5">
                                    <td class="px-3 py-2.5">
                                        <div class="flex items-center gap-2">
                                            <x-filament::badge :color="$bill['type_color']" size="sm">
                                                {{ $bill['type_label'] }}
                                            </x-filament::badge>
                                            <x-filament::link :href="$bill['url']" class="font-mono text-xs font-semibold">
                                                {{ $bill['document_number'] }}
                                            </x-filament::link>
                                        </div>
                                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                            {{ $bill['contact_name'] }}
                                        </p>
                                    </td>
                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <p class="text-xs font-medium text-gray-950 dark:text-white">
                                            {{ $bill['due_date_label'] }}
                                        </p>
                                        <x-filament::badge :color="$bill['status_color']" size="sm" class="mt-1">
                                            {{ $bill['status_label'] }}
                                        </x-filament::badge>
                                    </td>
                                    <td class="px-3 py-2.5 text-right font-semibold tabular-nums whitespace-nowrap text-gray-950 dark:text-white">
                                        {{ $bill['formatted_amount'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        @if ($hasInventory)
            <!-- Low-stock alerts panel rendered exclusively when inventory module is active -->
            <x-filament::section
                heading="Peringatan Stok Menipis"
                description="Produk dengan kuantitas berada pada atau di bawah batas minimum."
                icon="heroicon-o-archive-box-x-mark"
                class="h-full"
            >
                <x-slot name="afterHeader">
                    <div class="flex items-center gap-2">
                        @if ($lowStockCount > 0)
                            <x-filament::badge color="warning" size="sm" class="tabular-nums">
                                {{ $lowStockCount }} item
                            </x-filament::badge>
                        @endif

                        @if ($inventoryUrl !== null)
                            <x-filament::button
                                tag="a"
                                :href="$inventoryUrl"
                                color="gray"
                                size="xs"
                                icon="heroicon-m-arrow-top-right-on-square"
                            >
                                Lihat Stok
                            </x-filament::button>
                        @endif
                    </div>
                </x-slot>

                @if (count($lowStocks) === 0)
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Seluruh stok barang berada di atas batas minimum aman.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                        Produk / SKU
                                    </th>
                                    <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                        Cabang
                                    </th>
                                    <th class="px-3 py-2 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                        Sisa / Min
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($lowStocks as $stock)
                                    <tr class="transition hover:bg-gray-50/70 dark:hover:bg-white/5">
                                        <td class="px-3 py-2.5">
                                            <p class="font-medium text-gray-950 dark:text-white">
                                                {{ $stock['product_name'] }}
                                            </p>
                                            <p class="font-mono text-xs text-gray-500 dark:text-gray-400">
                                                {{ $stock['sku'] }}
                                            </p>
                                        </td>
                                        <td class="px-3 py-2.5 text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">
                                            {{ $stock['branch_name'] }}
                                        </td>
                                        <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                            <x-filament::badge :color="$stock['is_out_of_stock'] ? 'danger' : 'warning'" size="sm" class="tabular-nums">
                                                {{ $stock['quantity_label'] }} / {{ $stock['min_alert_label'] }}
                                            </x-filament::badge>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-widgets::widget>
