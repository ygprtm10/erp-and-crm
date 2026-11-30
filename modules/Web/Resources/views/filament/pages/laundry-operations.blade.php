<!-- Laundry operations board built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Operational summary metrics across four native Filament fieldsets -->
    <x-filament::section
        heading="Ringkasan Antrean Laundry"
        description="Pantau cucian dalam proses, cucian siap diambil, tagihan belum lunas, dan pengambilan hari ini."
    >
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-filament::fieldset label="Antrean Aktif">
                <p class="pt-1 text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                    {{ $this->summaryMetrics['active_orders'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Siap Diambil">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->summaryMetrics['ready_orders'] }}
                    </p>
                    <x-filament::badge color="primary">Rak</x-filament::badge>
                </div>
            </x-filament::fieldset>

            <x-filament::fieldset label="Belum Lunas">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->summaryMetrics['unpaid_orders'] }}
                    </p>
                    <x-filament::badge color="danger">Tagihan</x-filament::badge>
                </div>
            </x-filament::fieldset>

            <x-filament::fieldset label="Selesai Hari Ini">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->summaryMetrics['completed_today'] }}
                    </p>
                    <x-filament::badge color="success">Diambil</x-filament::badge>
                </div>
            </x-filament::fieldset>
        </div>
    </x-filament::section>

    <!-- Filter bar and active laundry queue table -->
    <x-filament::section
        heading="Daftar Cucian"
        description="Filter berdasarkan tahapan kerja atau cari nomor nota, lokasi rak, dan nama pelanggan."
    >
        <div class="mb-6 grid grid-cols-1 gap-4 md:grid-cols-2">
            <x-filament::fieldset label="Cari Nota / Rak / Pelanggan">
                <x-filament::input.wrapper>
                    <x-filament::input
                        type="text"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Ketik nomor nota, RAK-A2, atau nama pelanggan..."
                    />
                </x-filament::input.wrapper>
            </x-filament::fieldset>

            <x-filament::fieldset label="Filter Tahapan">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="stageFilter">
                        @foreach ($this->stageFilterOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </x-filament::fieldset>
        </div>

        @if (count($this->laundryOrders) === 0)
            <p class="py-6 text-sm text-gray-600 dark:text-gray-400">
                Tidak ada nota laundry yang cocok dengan filter saat ini.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Nota &amp; Pelanggan</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Layanan &amp; Berat</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Tahap &amp; Rak</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Estimasi &amp; Tagihan</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($this->laundryOrders as $order)
                            <tr class="text-gray-950 dark:text-white">
                                <td class="px-4 py-3 text-left align-top">
                                    <p class="font-mono text-xs font-semibold">{{ $order['order_number'] }}</p>
                                    <p class="mt-0.5 font-medium">{{ $order['customer_name'] }}</p>
                                </td>
                                <td class="px-4 py-3 text-left align-top text-gray-700 dark:text-gray-300">
                                    <p>{{ $order['items_summary'] }}</p>
                                </td>
                                <td class="px-4 py-3 text-left align-top whitespace-nowrap">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <x-filament::badge :color="$order['order_status_color']">
                                            {{ $order['current_stage'] }}
                                        </x-filament::badge>
                                        <x-filament::badge color="gray">
                                            Rak: {{ $order['rack_location'] }}
                                        </x-filament::badge>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-left align-top whitespace-nowrap">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $order['estimated_ready'] }}</p>
                                    <div class="mt-1 flex items-center gap-2">
                                        <span class="font-semibold tabular-nums">{{ $order['formatted_total'] }}</span>
                                        <x-filament::badge :color="$order['payment_status_color']">
                                            {{ $order['payment_status_label'] }}
                                        </x-filament::badge>
                                    </div>
                                    @if ($order['has_remaining_balance'])
                                        <p class="mt-0.5 text-xs tabular-nums text-amber-600 dark:text-amber-400">
                                            Sisa: {{ $order['formatted_remaining_balance'] }}
                                        </p>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right align-top whitespace-nowrap">
                                    @if (! $order['is_completed'])
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            <x-filament::button
                                                wire:click="mountAction('advanceStage', { orderId: {{ $order['id'] }} })"
                                                size="xs"
                                                color="info"
                                                icon="heroicon-m-arrow-right-circle"
                                            >
                                                Lanjut Tahap &amp; Atur Rak
                                            </x-filament::button>

                                            <x-filament::button
                                                wire:click="mountAction('markPickedUp', { orderId: {{ $order['id'] }} })"
                                                size="xs"
                                                color="success"
                                                icon="heroicon-m-check-badge"
                                            >
                                                Bayar &amp; Diambil
                                            </x-filament::button>
                                        </div>
                                    @else
                                        <x-filament::badge color="success">Sudah Diambil</x-filament::badge>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
