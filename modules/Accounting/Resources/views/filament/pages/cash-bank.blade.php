<!-- Native Filament 5 Cash & Bank workspace displaying real-time balances and chronological account mutations -->
<x-filament-panels::page>
    <!-- Combined Cash & Bank balance overview banner -->
    <x-filament::section
        heading="Ringkasan Saldo Kas & Bank"
        description="Saldo real-time seluruh rekening Kas & Bank berdasarkan jurnal yang telah diposting."
        icon="heroicon-o-building-library"
    >
        <x-slot name="afterHeader">
            <x-filament::badge color="primary" class="tabular-nums whitespace-nowrap">
                Total: {{ $this->balancesData['formatted_total_balance'] }}
            </x-filament::badge>
        </x-slot>

        @if (count($this->balancesData['accounts']) === 0)
            <p class="text-sm text-gray-600 dark:text-gray-400">
                Belum ada akun yang ditandai sebagai Akun Kas &amp; Bank di Daftar Akun (COA).
            </p>
        @else
            <!-- Cash & Bank account balance cards grid -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->balancesData['accounts'] as $account)
                    <div
                        class="flex flex-col justify-between rounded-xl border p-4 transition {{ $this->selectedAccountId === $account['account_id'] ? 'border-primary-600 bg-primary-50/40 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:ring-primary-400' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }}"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span class="font-mono text-xs text-gray-500 dark:text-gray-400">
                                    {{ $account['code'] }}
                                </span>
                                <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                                    {{ $account['name'] }}
                                </h3>
                            </div>

                            @if ($this->selectedAccountId === $account['account_id'])
                                <x-filament::badge color="primary" size="sm">
                                    Dipilih
                                </x-filament::badge>
                            @endif
                        </div>

                        <p class="mt-4 text-xl font-bold tabular-nums {{ $account['is_negative'] ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                            {{ $account['formatted_balance'] }}
                        </p>

                        <div class="mt-4 flex justify-end">
                            <x-filament::button
                                wire:click="selectAccount({{ $account['account_id'] }})"
                                :color="$this->selectedAccountId === $account['account_id'] ? 'primary' : 'gray'"
                                size="sm"
                                icon="heroicon-m-list-bullet"
                            >
                                Lihat Mutasi
                            </x-filament::button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>

    <!-- Mutation account and date-range filter form -->
    <form id="cash-bank-filter-form" wire:submit="applyFilters">
        {{ $this->form }}
    </form>

    @if ($this->mutationsData !== null)
        <!-- Chronological account mutation table section -->
        <x-filament::section
            :heading="'Mutasi Rekening • ' . $this->mutationsData['account_code'] . ' - ' . $this->mutationsData['account_name']"
            :description="'Periode ' . $this->mutationsData['start_date'] . ' s/d ' . $this->mutationsData['end_date']"
            icon="heroicon-o-document-text"
        >
            <!-- Opening, Total In/Out, and Closing balance summary cards -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
                <x-filament::fieldset label="Saldo Awal">
                    <p class="text-base font-semibold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->mutationsData['formatted_opening_balance'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Total Uang Masuk">
                    <p class="text-base font-semibold tabular-nums text-success-600 dark:text-success-400">
                        {{ $this->mutationsData['formatted_total_in'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Total Uang Keluar">
                    <p class="text-base font-semibold tabular-nums text-danger-600 dark:text-danger-400">
                        {{ $this->mutationsData['formatted_total_out'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Saldo Akhir">
                    <p class="text-base font-bold tabular-nums text-primary-600 dark:text-primary-400">
                        {{ $this->mutationsData['formatted_closing_balance'] }}
                    </p>
                </x-filament::fieldset>
            </div>

            <!-- Chronological ledger lines table -->
            <div class="mt-6 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Tanggal</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">No. Jurnal</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Keterangan</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Tag</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Masuk</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Keluar</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Saldo Berjalan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @forelse ($this->mutationsData['mutations'] as $row)
                            <tr class="text-gray-950 dark:text-white">
                                <td class="px-4 py-3 whitespace-nowrap">{{ $row['journal_date'] }}</td>
                                <td class="px-4 py-3 font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['journal_number'] }}</td>
                                <td class="px-4 py-3">{{ $row['description'] }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        @forelse ($row['tags'] as $tagName)
                                            <x-filament::badge color="primary" size="sm">
                                                {{ $tagName }}
                                            </x-filament::badge>
                                        @empty
                                            <span class="text-xs text-gray-500 dark:text-gray-400">-</span>
                                        @endforelse
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums text-success-600 dark:text-success-400 whitespace-nowrap">{{ $row['formatted_debit'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums text-danger-600 dark:text-danger-400 whitespace-nowrap">{{ $row['formatted_credit'] }}</td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums whitespace-nowrap">{{ $row['formatted_running_balance'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="px-4 py-4 text-left text-gray-600 dark:text-gray-400" colspan="7">
                                    Tidak ada mutasi jurnal pada rentang tanggal ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>

