<x-filament-widgets::widget>
    <!-- Zero-PHP Filament 5 widget listing real-time balances for all tenant Cash & Bank accounts -->
    <x-filament::section
        heading="Saldo Kas & Bank"
        description="Saldo berjalan per rekening Kas & Bank aktif sesuai jurnal terposting."
        icon="heroicon-o-building-library"
        class="h-full"
    >
        <x-slot name="afterHeader">
            @if ($cashBankUrl !== null)
                <x-filament::button
                    tag="a"
                    :href="$cashBankUrl"
                    color="gray"
                    size="xs"
                    icon="heroicon-m-arrow-top-right-on-square"
                >
                    Lihat Kas &amp; Bank
                </x-filament::button>
            @endif
        </x-slot>

        @if (count($accounts) === 0)
            <!-- Empty state when no Cash & Bank accounts are configured -->
            <p class="text-sm text-gray-600 dark:text-gray-400">
                Belum ada akun Kas &amp; Bank yang aktif pada Daftar Akun (COA).
            </p>
        @else
            <!-- Cash & Bank account list with proportion bars -->
            <div class="space-y-3.5">
                @foreach ($accounts as $account)
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <span class="font-mono text-xs text-gray-500 dark:text-gray-400">
                                    {{ $account['code'] }}
                                </span>
                                <p class="truncate text-sm font-medium text-gray-950 dark:text-white">
                                    {{ $account['name'] }}
                                </p>
                            </div>

                            <p class="shrink-0 text-sm font-semibold tabular-nums {{ $account['is_negative'] ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                                {{ $account['formatted_balance'] }}
                            </p>
                        </div>

                        <div class="h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                            <div
                                class="h-full rounded-full bg-primary-600 dark:bg-primary-500"
                                style="{{ $account['share_width_style'] }}"
                            ></div>
                        </div>
                    </div>
                @endforeach

                <!-- Combined total balance footer -->
                <div class="flex items-center justify-between border-t border-gray-200 pt-3.5 dark:border-white/10">
                    <span class="text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                        Total Gabungan
                    </span>
                    <span class="text-base font-bold tabular-nums {{ $isTotalNegative ? 'text-danger-600 dark:text-danger-400' : 'text-primary-600 dark:text-primary-400' }}">
                        {{ $formattedTotalBalance }}
                    </span>
                </div>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
