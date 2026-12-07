<x-filament-widgets::widget>
    <!-- Zero-PHP Filament 5 widget rendering Kledo-style Accounts Receivable and Accounts Payable overview cards -->
    @if ($receivable !== null && $payable !== null)
        <!-- Balanced two-column grid aligning AR (left) and AP (right) cards at equal height -->
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <!-- Left card: Accounts Receivable (Tagihan yang Perlu Diterima) -->
            <x-filament::section
                heading="Tagihan yang Perlu Diterima"
                :description="'Piutang Penjualan • Periode ' . $periodLabel"
                icon="heroicon-o-arrow-down-tray"
                class="h-full"
            >
                <x-slot name="afterHeader">
                    <x-filament::button
                        tag="a"
                        :href="$receivable['url']"
                        color="gray"
                        size="xs"
                        icon="heroicon-m-arrow-top-right-on-square"
                    >
                        Lihat Penjualan
                    </x-filament::button>
                </x-slot>

                <!-- Primary AR balance and collection progress bar -->
                <div class="space-y-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                Total Sisa Piutang
                            </p>
                            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-950 dark:text-white">
                                {{ $receivable['formatted_total'] }}
                            </p>
                        </div>

                        <x-filament::badge color="info" size="sm" class="tabular-nums">
                            {{ $receivable['open_count'] }} tagihan aktif
                        </x-filament::badge>
                    </div>

                    <!-- Collection rate progress indicator -->
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-xs text-gray-600 dark:text-gray-400">
                            <span>Rasio Tertagih Periode Ini</span>
                            <span class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ $receivable['collection_rate'] }}%</span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                            <div
                                class="h-full rounded-full bg-primary-600 transition-all duration-300 dark:bg-primary-500"
                                style="{{ $receivable['collection_width_style'] }}"
                            ></div>
                        </div>
                    </div>

                    <!-- Three-column AR status breakdown -->
                    <div class="grid grid-cols-1 gap-3 border-t border-gray-200 pt-4 sm:grid-cols-3 dark:border-white/10">
                        <div class="rounded-lg border border-gray-200/80 bg-gray-50/70 p-3 dark:border-white/10 dark:bg-white/5">
                            <p class="text-xs text-gray-500 dark:text-gray-400">Belum Jatuh Tempo</p>
                            <p class="mt-1 text-sm font-semibold tabular-nums text-gray-950 dark:text-white">
                                {{ $receivable['formatted_unmatured'] }}
                            </p>
                            <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                {{ $receivable['unmatured_count'] }} faktur
                            </p>
                        </div>

                        <div class="rounded-lg border border-danger-200/70 bg-danger-50/50 p-3 dark:border-danger-500/20 dark:bg-danger-500/10">
                            <p class="text-xs text-danger-700 dark:text-danger-300">Jatuh Tempo</p>
                            <p class="mt-1 text-sm font-semibold tabular-nums text-danger-700 dark:text-danger-300">
                                {{ $receivable['formatted_overdue'] }}
                            </p>
                            <p class="mt-0.5 text-xs tabular-nums text-danger-600/80 dark:text-danger-400">
                                {{ $receivable['overdue_count'] }} faktur
                            </p>
                        </div>

                        <div class="rounded-lg border border-success-200/70 bg-success-50/50 p-3 dark:border-success-500/20 dark:bg-success-500/10">
                            <p class="text-xs text-success-700 dark:text-success-300">Lunas Periode Ini</p>
                            <p class="mt-1 text-sm font-semibold tabular-nums text-success-700 dark:text-success-300">
                                {{ $receivable['formatted_paid_in_period'] }}
                            </p>
                            <p class="mt-0.5 text-xs tabular-nums text-success-600/80 dark:text-success-400">
                                {{ $receivable['paid_in_period_count'] }} pembayaran
                            </p>
                        </div>
                    </div>
                </div>
            </x-filament::section>

            <!-- Right card: Accounts Payable (Tagihan yang Perlu Dibayar) -->
            <x-filament::section
                heading="Tagihan yang Perlu Dibayar"
                :description="'Utang Pembelian • Periode ' . $periodLabel"
                icon="heroicon-o-arrow-up-tray"
                class="h-full"
            >
                <x-slot name="afterHeader">
                    <x-filament::button
                        tag="a"
                        :href="$payable['url']"
                        color="gray"
                        size="xs"
                        icon="heroicon-m-arrow-top-right-on-square"
                    >
                        Lihat Pembelian
                    </x-filament::button>
                </x-slot>

                <!-- Primary AP balance and payment progress bar -->
                <div class="space-y-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                Total Sisa Utang
                            </p>
                            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-950 dark:text-white">
                                {{ $payable['formatted_total'] }}
                            </p>
                        </div>

                        <x-filament::badge color="warning" size="sm" class="tabular-nums">
                            {{ $payable['open_count'] }} tagihan aktif
                        </x-filament::badge>
                    </div>

                    <!-- Payment settlement rate progress indicator -->
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-xs text-gray-600 dark:text-gray-400">
                            <span>Rasio Terbayar Periode Ini</span>
                            <span class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ $payable['payment_rate'] }}%</span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                            <div
                                class="h-full rounded-full bg-warning-500 transition-all duration-300 dark:bg-warning-400"
                                style="{{ $payable['payment_width_style'] }}"
                            ></div>
                        </div>
                    </div>

                    <!-- Three-column AP status breakdown -->
                    <div class="grid grid-cols-1 gap-3 border-t border-gray-200 pt-4 sm:grid-cols-3 dark:border-white/10">
                        <div class="rounded-lg border border-gray-200/80 bg-gray-50/70 p-3 dark:border-white/10 dark:bg-white/5">
                            <p class="text-xs text-gray-500 dark:text-gray-400">Belum Jatuh Tempo</p>
                            <p class="mt-1 text-sm font-semibold tabular-nums text-gray-950 dark:text-white">
                                {{ $payable['formatted_unmatured'] }}
                            </p>
                            <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                {{ $payable['unmatured_count'] }} tagihan
                            </p>
                        </div>

                        <div class="rounded-lg border border-danger-200/70 bg-danger-50/50 p-3 dark:border-danger-500/20 dark:bg-danger-500/10">
                            <p class="text-xs text-danger-700 dark:text-danger-300">Jatuh Tempo</p>
                            <p class="mt-1 text-sm font-semibold tabular-nums text-danger-700 dark:text-danger-300">
                                {{ $payable['formatted_overdue'] }}
                            </p>
                            <p class="mt-0.5 text-xs tabular-nums text-danger-600/80 dark:text-danger-400">
                                {{ $payable['overdue_count'] }} tagihan
                            </p>
                        </div>

                        <div class="rounded-lg border border-success-200/70 bg-success-50/50 p-3 dark:border-success-500/20 dark:bg-success-500/10">
                            <p class="text-xs text-success-700 dark:text-success-300">Lunas Periode Ini</p>
                            <p class="mt-1 text-sm font-semibold tabular-nums text-success-700 dark:text-success-300">
                                {{ $payable['formatted_paid_in_period'] }}
                            </p>
                            <p class="mt-0.5 text-xs tabular-nums text-success-600/80 dark:text-success-400">
                                {{ $payable['paid_in_period_count'] }} pembayaran
                            </p>
                        </div>
                    </div>
                </div>
            </x-filament::section>
        </div>
    @endif
</x-filament-widgets::widget>
