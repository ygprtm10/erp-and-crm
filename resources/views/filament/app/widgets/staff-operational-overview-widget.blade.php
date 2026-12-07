<x-filament-widgets::widget>
    <!-- Zero-PHP Filament 5 operational workspace widget for Cashier and WarehouseStaff roles without exposing company financial reports -->
    <div class="space-y-6">
        <!-- Staff welcome header and role-gated shortcuts -->
        <x-filament::section>
            <x-slot name="heading">
                Selamat Datang, {{ $userName }}
            </x-slot>

            <x-slot name="description">
                {{ $companyName }} • {{ $roleDescription }}
            </x-slot>

            <x-slot name="afterHeader">
                <x-filament::badge :color="$roleColor">
                    Peran: {{ $roleLabel }}
                </x-filament::badge>
            </x-slot>

            @if ($isCashier && $cashierMetrics !== null)
                <!-- Cashier shift status and daily POS operational summary -->
                <div class="mb-5 grid grid-cols-1 gap-4 md:grid-cols-3">
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            Status Shift Kasir
                        </p>
                        <div class="mt-2">
                            <x-filament::badge :color="$cashierMetrics['shift_status_color']">
                                {{ $cashierMetrics['shift_status_label'] }}
                            </x-filament::badge>
                        </div>
                    </div>

                    <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            Transaksi Kasir Hari Ini
                        </p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-gray-950 dark:text-white">
                            {{ $cashierMetrics['today_orders_count'] }} transaksi
                        </p>
                    </div>

                    <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            Omzet Shift / Kasir Hari Ini
                        </p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-primary-600 dark:text-primary-400">
                            {{ $cashierMetrics['today_sales_formatted'] }}
                        </p>
                    </div>
                </div>
            @endif

            @if ($isWarehouse && $warehouseMetrics !== null)
                <!-- Warehouse low-stock and pending purchase order operational counters -->
                <div class="mb-5 grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            Peringatan Stok Menipis
                        </p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-warning-600 dark:text-warning-400">
                            {{ $warehouseMetrics['low_stock_count'] }} item
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            Stok berada pada atau di bawah batas minimum.
                        </p>
                    </div>

                    <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            Pesanan Pembelian Menunggu Terima
                        </p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-primary-600 dark:text-primary-400">
                            {{ $warehouseMetrics['pending_po_count'] }} pesanan
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            Status Draft atau Terkirim siap diproses penerimaan.
                        </p>
                    </div>
                </div>
            @endif

            @if (! empty($shortcuts))
                <div class="flex flex-wrap gap-3">
                    @foreach ($shortcuts as $shortcut)
                        <x-filament::button
                            tag="a"
                            :href="$shortcut['url']"
                            :color="$shortcut['color']"
                            :icon="$shortcut['icon']"
                        >
                            {{ $shortcut['label'] }}
                        </x-filament::button>
                    @endforeach
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-widgets::widget>
