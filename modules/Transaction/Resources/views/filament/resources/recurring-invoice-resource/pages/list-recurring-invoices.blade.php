<!-- Recurring invoices list page displaying optional native Dry Run simulation results above the standard table -->
<x-filament-panels::page>
    @if ($simulationResult !== null)
        <!-- Native Filament section rendering read-only Dry Run simulation summary and schedules -->
        <x-filament::section
            heading="Hasil Simulasi Tagihan Berulang (Dry Run)"
            :description="'Evaluasi jadwal aktif per ' . $simulationResult['reference_date_formatted'] . ' — 0 perubahan database & 0 WhatsApp dikirim.'"
            icon="heroicon-o-beaker"
        >
            <x-slot name="afterHeader">
                <div class="flex items-center gap-2">
                    <x-filament::badge color="info">
                        Dry Run (Read-Only)
                    </x-filament::badge>
                    <x-filament::button
                        wire:click="clearSimulationResult"
                        color="gray"
                        size="sm"
                        icon="heroicon-m-x-mark"
                    >
                        Tutup Simulasi
                    </x-filament::button>
                </div>
            </x-slot>

            <!-- High-level simulation KPI summary cards -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <x-filament::fieldset label="Jadwal Akan Terbit">
                    <p class="text-xl font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $simulationResult['eligible_count'] }} jadwal
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Total Estimasi Tagihan">
                    <p class="text-xl font-bold tabular-nums text-primary-600 dark:text-primary-400">
                        {{ $simulationResult['formatted_total_estimated_amount'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Jadwal Dilewati">
                    <p class="text-xl font-bold tabular-nums text-gray-600 dark:text-gray-300">
                        {{ $simulationResult['skipped_count'] }} jadwal
                    </p>
                </x-filament::fieldset>
            </div>

            <!-- Eligible recurring schedules table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                    Daftar Jadwal Memenuhi Syarat Terbit
                </h4>

                @if (count($simulationResult['eligible_items']) === 0)
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Tidak ada jadwal yang jatuh tempo terbit pada tanggal simulasi ini.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Jadwal</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Pelanggan</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Tag / Divisi</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Tgl Terbit</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Jatuh Tempo</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Estimasi Nominal</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($simulationResult['eligible_items'] as $item)
                                    <tr class="text-gray-950 dark:text-white">
                                        <td class="px-4 py-3 font-medium">{{ $item['name'] }}</td>
                                        <td class="px-4 py-3">{{ $item['contact_name'] }}</td>
                                        <td class="px-4 py-3">
                                            <div class="flex flex-wrap gap-1">
                                                @forelse ($item['tags'] as $tagName)
                                                    <x-filament::badge color="primary" size="sm">
                                                        {{ $tagName }}
                                                    </x-filament::badge>
                                                @empty
                                                    <span class="text-xs text-gray-500 dark:text-gray-400">-</span>
                                                @endforelse
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 whitespace-nowrap">{{ $item['next_run_date'] }}</td>
                                        <td class="px-4 py-3 whitespace-nowrap">{{ $item['due_date'] }}</td>
                                        <td class="px-4 py-3 text-right font-semibold tabular-nums whitespace-nowrap">{{ $item['formatted_estimated_total'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            @if (count($simulationResult['skipped_items']) > 0)
                <!-- Skipped recurring schedules table explaining why each schedule will not trigger -->
                <div class="mt-6 space-y-3">
                    <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                        Jadwal Dilewati
                    </h4>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Jadwal</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Pelanggan</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Tgl Terbit</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Alasan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($simulationResult['skipped_items'] as $skipped)
                                    <tr class="text-gray-700 dark:text-gray-300">
                                        <td class="px-4 py-3 font-medium">{{ $skipped['name'] }}</td>
                                        <td class="px-4 py-3">{{ $skipped['contact_name'] }}</td>
                                        <td class="px-4 py-3 whitespace-nowrap">{{ $skipped['next_run_date'] }}</td>
                                        <td class="px-4 py-3">{{ $skipped['reason'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </x-filament::section>
    @endif

    <!-- Standard Filament resource table -->
    {{ $this->table }}
</x-filament-panels::page>

