<!-- KPI scorecard and employee performance ranking page built strictly with native Filament 5 components -->
<x-filament-panels::page>
    <!-- Period selector form powered by Filament Schema -->
    <form id="kpi-period-filter-form" wire:submit="refreshScorecard">
        {{ $this->form }}
    </form>

    <!-- Active period summary metrics section -->
    <x-filament::section
        :heading="$this->scorecardData['period_name']"
        :description="'Rentang Evaluasi: ' . $this->scorecardData['period_range']"
    >
        <x-slot name="afterHeader">
            <x-filament::badge :color="$this->scorecardData['period_status_color']">
                {{ $this->scorecardData['period_status_label'] }}
            </x-filament::badge>
        </x-slot>

        <!-- Four KPI summary metric fieldsets with spacious padding and tabular-nums alignment -->
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
            <x-filament::fieldset label="Total Karyawan Dinilai">
                <p class="pt-1 text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                    {{ $this->scorecardData['total_evaluated'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Rata-rata Skor KPI">
                <p class="pt-1 text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                    {{ $this->scorecardData['average_score'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Jumlah Grade A / B">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->scorecardData['grade_ab_count'] }}
                    </p>
                    <x-filament::badge color="success">Top Tier</x-filament::badge>
                </div>
            </x-filament::fieldset>

            <x-filament::fieldset label="Total Estimasi Bonus KPI">
                <p class="pt-1 text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                    {{ $this->scorecardData['formatted_total_bonus'] }}
                </p>
            </x-filament::fieldset>
        </div>
    </x-filament::section>

    <!-- Employee ranking and scorecard table section -->
    <x-filament::section
        heading="Peringkat &amp; Scorecard Karyawan"
        description="Urutan peringkat skor akhir KPI, grade bonus, status persetujuan, dan sinkronisasi payroll."
    >
        @if (count($this->scorecardData['rows']) === 0)
            <p class="py-4 text-sm text-gray-600 dark:text-gray-400">
                Belum ada evaluasi karyawan untuk periode KPI yang dipilih. Silakan generate evaluasi pada menu Periode Penilaian.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Peringkat</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">NIP</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Nama Karyawan</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Departemen</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Total Bobot</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Skor Akhir</th>
                            <th class="px-4 py-3 text-center text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Grade</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Estimasi Bonus</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Status</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Payroll</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($this->scorecardData['rows'] as $row)
                            <tr class="text-gray-950 dark:text-white">
                                <td class="px-4 py-3 text-left font-semibold tabular-nums whitespace-nowrap">#{{ $row['rank'] }}</td>
                                <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['employee_code'] }}</td>
                                <td class="px-4 py-3 text-left font-medium">{{ $row['employee_name'] }}</td>
                                <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400">{{ $row['department_name'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['total_weight'] }}</td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums whitespace-nowrap">{{ $row['final_score'] }}</td>
                                <td class="px-4 py-3 text-center whitespace-nowrap">
                                    <x-filament::badge :color="$row['grade_color']">
                                        {{ $row['grade'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-4 py-3 text-right font-medium tabular-nums whitespace-nowrap">{{ $row['formatted_bonus'] }}</td>
                                <td class="px-4 py-3 text-left whitespace-nowrap">
                                    <x-filament::badge :color="$row['status_color']">
                                        {{ $row['status_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-4 py-3 text-left whitespace-nowrap">
                                    <x-filament::badge :color="$row['payroll_color']">
                                        {{ $row['payroll_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <x-filament::button
                                        tag="a"
                                        :href="$row['detail_url']"
                                        size="sm"
                                        color="gray"
                                        icon="heroicon-m-eye"
                                    >
                                        Detail
                                    </x-filament::button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>

