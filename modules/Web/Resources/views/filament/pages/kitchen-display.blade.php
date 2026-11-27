<!-- Kitchen Display System (KDS) board built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Live polling container refreshing KDS tickets every 10 seconds -->
    <div wire:poll.10s class="space-y-6">
        <!-- Active kitchen workload summary across four native fieldsets -->
        <x-filament::section
            heading="Antrean Dapur Aktif"
            description="Pesanan QR Meja dan POS diurutkan FIFO dari yang paling awal masuk."
        >
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-filament::fieldset label="Pesanan Aktif">
                    <p class="pt-1 text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->kitchenMetrics['active_orders'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Item Antrean">
                    <div class="flex items-center justify-between gap-2 pt-1">
                        <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                            {{ $this->kitchenMetrics['queued_items'] }}
                        </p>
                        <x-filament::badge color="warning">Menunggu</x-filament::badge>
                    </div>
                </x-filament::fieldset>

                <x-filament::fieldset label="Sedang Dimasak">
                    <div class="flex items-center justify-between gap-2 pt-1">
                        <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                            {{ $this->kitchenMetrics['cooking_items'] }}
                        </p>
                        <x-filament::badge color="info">Dimasak</x-filament::badge>
                    </div>
                </x-filament::fieldset>

                <x-filament::fieldset label="Item Selesai">
                    <div class="flex items-center justify-between gap-2 pt-1">
                        <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                            {{ $this->kitchenMetrics['done_items'] }}
                        </p>
                        <x-filament::badge color="success">Siap</x-filament::badge>
                    </div>
                </x-filament::fieldset>
            </div>
        </x-filament::section>

        <!-- Responsive grid of FIFO kitchen order cards -->
        @if (count($this->kitchenOrders) === 0)
            <x-filament::section
                heading="Belum Ada Antrean Dapur"
                description="Pesanan baru dari QR Order Meja atau POS akan muncul otomatis di papan ini."
            >
                <p class="py-4 text-sm text-gray-600 dark:text-gray-400">
                    Semua pesanan dapur saat ini sudah selesai disajikan.
                </p>
            </x-filament::section>
        @else
            <div class="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($this->kitchenOrders as $order)
                    <x-filament::section
                        :heading="$order['table_label']"
                        :description="$order['order_number'] . ' • ' . $order['created_time'] . ' (' . $order['waiting_label'] . ')'"
                    >
                        <x-slot name="afterHeader">
                            <div class="flex items-center gap-2">
                                <x-filament::badge color="gray">{{ $order['channel_label'] }}</x-filament::badge>
                                <x-filament::badge :color="$order['status_color']">{{ $order['status_label'] }}</x-filament::badge>
                            </div>
                        </x-slot>

                        <div class="space-y-4">
                            @if ($order['notes'])
                                <x-filament::fieldset label="Catatan Pesanan">
                                    <p class="pt-1 text-sm text-gray-700 dark:text-gray-300">
                                        {{ $order['notes'] }}
                                    </p>
                                </x-filament::fieldset>
                            @endif

                            <!-- Individual kitchen line items with quick progression controls -->
                            <div class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10">
                                @foreach ($order['items'] as $item)
                                    <div class="space-y-3 p-3.5">
                                        <div class="flex items-start justify-between gap-3">
                                            <div>
                                                <p class="text-sm font-semibold text-gray-950 dark:text-white">
                                                    <span class="tabular-nums">{{ $item['qty'] }}x</span> {{ $item['name'] }}
                                                </p>
                                                @if ($item['notes'])
                                                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                                        Catatan: {{ $item['notes'] }}
                                                    </p>
                                                @endif
                                            </div>

                                            <x-filament::badge :color="$item['status_color']">
                                                {{ $item['status_label'] }}
                                            </x-filament::badge>
                                        </div>

                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            @if ($item['is_queued'])
                                                <x-filament::button
                                                    wire:click="advanceItemStatus({{ $item['id'] }}, 'cooking')"
                                                    size="xs"
                                                    color="info"
                                                    icon="heroicon-m-fire"
                                                >
                                                    Mulai Masak
                                                </x-filament::button>
                                            @endif

                                            @if ($item['is_queued'] || $item['is_cooking'])
                                                <x-filament::button
                                                    wire:click="advanceItemStatus({{ $item['id'] }}, 'done')"
                                                    size="xs"
                                                    color="success"
                                                    icon="heroicon-m-check"
                                                >
                                                    Selesai
                                                </x-filament::button>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <!-- Ticket-level action marking all items served -->
                            <div class="flex items-center justify-end pt-1">
                                <x-filament::button
                                    wire:click="markOrderServed({{ $order['id'] }})"
                                    size="sm"
                                    color="primary"
                                    icon="heroicon-m-check-badge"
                                >
                                    Tandai Semua Disajikan
                                </x-filament::button>
                            </div>
                        </div>
                    </x-filament::section>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-panels::page>

