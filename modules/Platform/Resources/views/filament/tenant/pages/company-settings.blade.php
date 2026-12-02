<!-- Tenant company settings page built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Form container delegating configuration updates to UpdateCompanySettingsAction -->
    <form wire:submit="save">
        <!-- Rendered Filament form schema -->
        {{ $this->form }}

        <!-- Submit button row aligned cleanly at the bottom right -->
        <div class="mt-6 flex items-center justify-end gap-3">
            <x-filament::button
                type="submit"
                icon="heroicon-m-check"
                color="primary"
            >
                Save Settings
            </x-filament::button>
        </div>
    </form>

    <!-- Dry-run membership auto-billing simulation results panel -->
    @if ($simulationResult !== null)
        <x-filament::section
            heading="Hasil Simulasi Auto-Billing (Dry Run)"
            description="Tanggal Simulasi: {{ $simulationResult['reference_date_formatted'] }} • Batas Jatuh Tempo: {{ $simulationResult['cutoff_date_formatted'] }}"
            icon="heroicon-o-beaker"
        >
            <!-- Dismiss action in section header -->
            <x-slot name="afterHeader">
                <x-filament::button
                    type="button"
                    color="gray"
                    size="sm"
                    icon="heroicon-m-x-mark"
                    wire:click="clearSimulationResult"
                >
                    Tutup Hasil Simulasi
                </x-filament::button>
            </x-slot>

            <!-- Summary counters using native Filament badges -->
            <div class="flex flex-wrap items-center gap-3 pb-4">
                <x-filament::badge color="success">
                    Akan Ditagih: {{ $simulationResult['eligible_count'] }}
                </x-filament::badge>

                <x-filament::badge color="warning">
                    Sudah Tertagih (Dilewati): {{ $simulationResult['skipped_already_billed_count'] }}
                </x-filament::badge>

                <x-filament::badge color="gray">
                    Belum Jatuh Tempo: {{ $simulationResult['skipped_not_due_count'] }}
                </x-filament::badge>
            </div>

            <!-- Eligible members table -->
            <div class="space-y-2">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                    Daftar Member Akan Ditagih
                </h4>

                @if (count($simulationResult['eligible_items']) === 0)
                    <p class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                        Tidak ada member yang memenuhi kriteria penagihan pada tanggal simulasi ini.
                    </p>
                @else
                    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Member</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Paket</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Berakhir</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Sisa Kuota</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Estimasi Tagihan</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Alasan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($simulationResult['eligible_items'] as $item)
                                    <tr class="text-gray-950 dark:text-white">
                                        <td class="px-4 py-3 text-left font-medium">{{ $item['member_name'] }}</td>
                                        <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-300">{{ $item['package_name'] }}</td>
                                        <td class="px-4 py-3 text-left tabular-nums whitespace-nowrap">{{ $item['expires_at_formatted'] }}</td>
                                        <td class="px-4 py-3 text-left tabular-nums whitespace-nowrap">{{ $item['remaining_quota'] }}</td>
                                        <td class="px-4 py-3 text-right font-medium tabular-nums whitespace-nowrap">{{ $item['estimated_amount_formatted'] }}</td>
                                        <td class="px-4 py-3 text-left">
                                            <x-filament::badge color="success">
                                                {{ $item['reason'] }}
                                            </x-filament::badge>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <!-- Skipped members breakdown when present -->
            @if (count($simulationResult['skipped_items']) > 0)
                <div class="mt-6 space-y-2">
                    <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                        Daftar Member Dilewati
                    </h4>

                    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Member</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Paket</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Berakhir</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Alasan Dilewati</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($simulationResult['skipped_items'] as $skipped)
                                    <tr class="text-gray-950 dark:text-white">
                                        <td class="px-4 py-3 text-left font-medium">{{ $skipped['member_name'] }}</td>
                                        <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-300">{{ $skipped['package_name'] }}</td>
                                        <td class="px-4 py-3 text-left tabular-nums whitespace-nowrap">{{ $skipped['expires_at_formatted'] }}</td>
                                        <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-300">{{ $skipped['reason'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
