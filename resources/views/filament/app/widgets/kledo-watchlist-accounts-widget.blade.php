<x-filament-widgets::widget>
    <!-- Zero-PHP Filament 5 widget rendering Kledo Watchlist Accounts comparing Selected Period vs YTD -->
    <x-filament::section
        heading="Akun Pantauan (Watchlist Account)"
        :description="'Ringkasan akun kunci periode ' . $periodLabel . ' dibandingkan ' . $ytdLabel . '.'"
        icon="heroicon-o-eye"
    >
        @if (count($rows) === 0)
            <!-- Empty state when no COA accounts exist -->
            <p class="text-sm text-gray-600 dark:text-gray-400">
                Belum ada akun pantauan yang terdaftar di Daftar Akun (COA).
            </p>
        @else
            <!-- Responsive Watchlist Accounts table with tabular numerals -->
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <th class="px-4 py-2.5 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                Kode
                            </th>
                            <th class="px-4 py-2.5 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                Nama Akun
                            </th>
                            <th class="px-4 py-2.5 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                Kategori
                            </th>
                            <th class="px-4 py-2.5 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                Periode Terpilih
                            </th>
                            <th class="px-4 py-2.5 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                Tahun Berjalan ({{ $ytdLabel }})
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($rows as $row)
                            <tr class="transition hover:bg-gray-50/70 dark:hover:bg-white/5">
                                <td class="px-4 py-3 font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">
                                    {{ $row['code'] }}
                                </td>
                                <td class="px-4 py-3 font-medium text-gray-950 dark:text-white">
                                    {{ $row['name'] }}
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <x-filament::badge :color="$row['category_color']" size="sm">
                                        {{ $row['category_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap {{ $row['is_period_negative'] ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                                    {{ $row['formatted_period_amount'] }}
                                </td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums whitespace-nowrap {{ $row['is_ytd_negative'] ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                                    {{ $row['formatted_ytd_amount'] }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
