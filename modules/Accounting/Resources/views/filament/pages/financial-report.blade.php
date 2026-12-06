<!-- Financial reports page displaying Trial Balance, Profit & Loss, Balance Sheet, and Cash Flow using native Filament 5 components -->
<x-filament-panels::page>
    <!-- Date range filter form with native Section footer submit action -->
    <form id="report-period-form" wire:submit="applyFilters">
        {{ $this->form }}
    </form>

    <!-- Native Filament tabs switching across all 4 accounting financial statements -->
    <x-filament::tabs label="Financial Report Views">
        <x-filament::tabs.item
            :active="$activeTab === 'trial_balance'"
            wire:click="setActiveTab('trial_balance')"
            icon="heroicon-m-scale"
        >
            Neraca Saldo (Trial Balance)
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$activeTab === 'profit_and_loss'"
            wire:click="setActiveTab('profit_and_loss')"
            icon="heroicon-m-presentation-chart-line"
        >
            Laba Rugi (Profit &amp; Loss)
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$activeTab === 'balance_sheet'"
            wire:click="setActiveTab('balance_sheet')"
            icon="heroicon-m-building-library"
        >
            Neraca (Balance Sheet)
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$activeTab === 'cash_flow'"
            wire:click="setActiveTab('cash_flow')"
            icon="heroicon-m-banknotes"
        >
            Arus Kas (Cash Flow)
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$activeTab === 'receivables_aging'"
            wire:click="setActiveTab('receivables_aging')"
            icon="heroicon-m-clock"
        >
            Umur Piutang (AR Aging)
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$activeTab === 'payables_aging'"
            wire:click="setActiveTab('payables_aging')"
            icon="heroicon-m-calendar-days"
        >
            Umur Utang (AP Aging)
        </x-filament::tabs.item>
    </x-filament::tabs>

    @if ($activeTab === 'trial_balance')
        <!-- Trial Balance section -->
        <x-filament::section
            heading="Neraca Saldo (Trial Balance)"
            description="Aggregated posted general ledger balances for the selected reporting period."
        >
            <x-slot name="afterHeader">
                <x-filament::badge :color="$this->trialBalanceData['badge_color']">
                    {{ $this->trialBalanceData['badge_label'] }}
                </x-filament::badge>
            </x-slot>

            @if (count($this->trialBalanceData['rows']) === 0)
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    No posted journal entries found in the selected period.
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Debit</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Credit</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Ending Balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($this->trialBalanceData['rows'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['debit'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['credit'] }}</td>
                                    <td class="px-4 py-3 text-right font-medium tabular-nums whitespace-nowrap">{{ $row['ending'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Total Keseluruhan</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->trialBalanceData['total_debit'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->trialBalanceData['total_credit'] }}</td>
                                <td class="px-4 py-3 text-right"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @elseif ($activeTab === 'profit_and_loss')
        <!-- Profit & Loss statement section with active Tag / Division badge indicator -->
        <x-filament::section
            heading="Laporan Laba Rugi (Profit &amp; Loss)"
            description="Posted revenue minus COGS and operating expenses for the selected reporting period."
        >
            <x-slot name="afterHeader">
                <x-filament::badge :color="$this->profitAndLossData['active_tag_color']" icon="heroicon-m-tag">
                    {{ $this->profitAndLossData['active_tag_label'] }}
                </x-filament::badge>
            </x-slot>
            <!-- Revenue group table -->
            <div class="space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Pendapatan (Revenue)</h4>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->profitAndLossData['revenues'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        No posted revenue entries.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Total Pendapatan</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->profitAndLossData['total_revenue'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Expense / COGS group table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Beban &amp; HPP (Expenses)</h4>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->profitAndLossData['expenses'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        No posted expense entries.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Total Beban &amp; HPP</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->profitAndLossData['total_expense'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Net profit / loss summary row -->
            <div class="mt-6 flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50/75 px-4 py-3 dark:border-white/10 dark:bg-white/5">
                <span class="text-base font-semibold text-gray-950 dark:text-white">Laba / Rugi Bersih</span>
                <x-filament::badge :color="$this->profitAndLossData['net_color']" class="tabular-nums whitespace-nowrap">
                    {{ $this->profitAndLossData['net_profit'] }}
                </x-filament::badge>
            </div>
        </x-filament::section>
    @elseif ($activeTab === 'balance_sheet')
        <!-- Balance Sheet (Neraca) cumulative statement as of end_date -->
        <x-filament::section
            heading="Neraca (Balance Sheet)"
            :description="'Posisi aset, kewajiban, dan ekuitas (termasuk laba berjalan) per ' . $this->balanceSheetData['as_of_label'] . '.'"
        >
            <x-slot name="afterHeader">
                <x-filament::badge :color="$this->balanceSheetData['badge_color']">
                    {{ $this->balanceSheetData['badge_label'] }}
                </x-filament::badge>
            </x-slot>

            <!-- Assets group table -->
            <div class="space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Aset (Assets)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->balanceSheetData['assets'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        Belum ada saldo aset.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Total Aset</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->balanceSheetData['total_assets'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Liabilities group table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Kewajiban (Liabilities)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->balanceSheetData['liabilities'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        Belum ada saldo kewajiban.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Total Kewajiban</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->balanceSheetData['total_liabilities'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Equity & current period earnings group table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Ekuitas &amp; Laba Berjalan (Equity)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($this->balanceSheetData['equity'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Total Ekuitas</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->balanceSheetData['total_equity'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Accounting equation verification bar -->
            <div class="mt-6 grid grid-cols-1 gap-4 md:grid-cols-2">
                <x-filament::fieldset label="Total Aset">
                    <p class="text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->balanceSheetData['total_assets'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Total Kewajiban + Ekuitas">
                    <p class="text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->balanceSheetData['total_liabilities_and_equity'] }}
                    </p>
                </x-filament::fieldset>
            </div>
        </x-filament::section>
    @elseif ($activeTab === 'cash_flow')
        <!-- Cash Flow Statement (Arus Kas) direct-method section -->
        <x-filament::section
            heading="Laporan Arus Kas (Cash Flow Statement)"
            description="Mutasi kas &amp; setara kas (1101 Kas, 1102 Bank) berdasarkan jurnal posted."
        >
            <x-slot name="afterHeader">
                <x-filament::badge :color="$this->cashFlowData['badge_color']">
                    {{ $this->cashFlowData['badge_label'] }}
                </x-filament::badge>
            </x-slot>

            <!-- Opening, Net Change, and Closing Cash summary cards -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <x-filament::fieldset label="Saldo Kas Awal">
                    <p class="text-lg font-semibold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->cashFlowData['opening_cash'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Perubahan Kas Bersih">
                    <x-filament::badge :color="$this->cashFlowData['net_change_color']" class="tabular-nums whitespace-nowrap">
                        {{ $this->cashFlowData['net_change'] }}
                    </x-filament::badge>
                </x-filament::fieldset>

                <x-filament::fieldset label="Saldo Kas Akhir">
                    <p class="text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->cashFlowData['closing_cash'] }}
                    </p>
                </x-filament::fieldset>
            </div>

            <!-- Operating activities table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Aktivitas Operasi (Operating Activities)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Cash Impact</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->cashFlowData['operating_items'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        Tidak ada arus kas aktivitas operasi pada periode ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Arus Kas Bersih Aktivitas Operasi</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->cashFlowData['operating_net'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Investing activities table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Aktivitas Investasi (Investing Activities)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Cash Impact</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->cashFlowData['investing_items'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        Tidak ada arus kas aktivitas investasi pada periode ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Arus Kas Bersih Aktivitas Investasi</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->cashFlowData['investing_net'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- Financing activities table -->
            <div class="mt-6 space-y-3">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Aktivitas Pendanaan (Financing Activities)</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Code</th>
                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Account Name</th>
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Cash Impact</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->cashFlowData['financing_items'] as $row)
                                <tr class="text-gray-950 dark:text-white">
                                    <td class="px-4 py-3 text-left font-mono text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">{{ $row['code'] }}</td>
                                    <td class="px-4 py-3 text-left">{{ $row['name'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['amount'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-4 py-3 text-left text-gray-600 dark:text-gray-400" colspan="3">
                                        Tidak ada arus kas aktivitas pendanaan pada periode ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                <td class="px-4 py-3 text-left" colspan="2">Arus Kas Bersih Aktivitas Pendanaan</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->cashFlowData['financing_net'] }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </x-filament::section>
    @elseif ($activeTab === 'receivables_aging')
        <!-- Accounts Receivable Aging (Umur Piutang) 5-bucket report section -->
        <x-filament::section
            heading="Laporan Umur Piutang (AR Aging)"
            :description="'Rincian sisa tagihan penjualan belum lunas per ' . $this->receivablesAgingData['as_of_label'] . '.'"
        >
            <x-slot name="afterHeader">
                <x-filament::badge :color="$this->receivablesAgingData['active_tag_color']" icon="heroicon-m-tag">
                    {{ $this->receivablesAgingData['active_tag_label'] }}
                </x-filament::badge>
            </x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Pelanggan</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Belum Jatuh Tempo</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">1–30 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">31–60 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">61–90 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">&gt; 90 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Total Piutang</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @forelse ($this->receivablesAgingData['rows'] as $row)
                            <tr class="text-gray-950 dark:text-white">
                                <td class="px-4 py-3 font-medium">{{ $row['contact_name'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['current'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['days_1_30'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['days_31_60'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['days_61_90'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-danger-600 dark:text-danger-400">{{ $row['days_over_90'] }}</td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums whitespace-nowrap">{{ $row['total'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="px-4 py-4 text-left text-gray-600 dark:text-gray-400" colspan="7">
                                    Tidak ada piutang yang belum dibayar.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <td class="px-4 py-3 text-left">Total Keseluruhan</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->receivablesAgingData['totals']['current'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->receivablesAgingData['totals']['days_1_30'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->receivablesAgingData['totals']['days_31_60'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->receivablesAgingData['totals']['days_61_90'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-danger-600 dark:text-danger-400">{{ $this->receivablesAgingData['totals']['days_over_90'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->receivablesAgingData['totals']['total'] }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </x-filament::section>
    @else
        <!-- Accounts Payable Aging (Umur Utang) 5-bucket report section -->
        <x-filament::section
            heading="Laporan Umur Utang (AP Aging)"
            :description="'Rincian sisa tagihan pembelian supplier belum lunas per ' . $this->payablesAgingData['as_of_label'] . '.'"
        >
            <x-slot name="afterHeader">
                <x-filament::badge :color="$this->payablesAgingData['active_tag_color']" icon="heroicon-m-tag">
                    {{ $this->payablesAgingData['active_tag_label'] }}
                </x-filament::badge>
            </x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Supplier</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Belum Jatuh Tempo</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">1–30 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">31–60 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">61–90 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">&gt; 90 Hari</th>
                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Total Utang</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @forelse ($this->payablesAgingData['rows'] as $row)
                            <tr class="text-gray-950 dark:text-white">
                                <td class="px-4 py-3 font-medium">{{ $row['contact_name'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['current'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['days_1_30'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['days_31_60'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $row['days_61_90'] }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-danger-600 dark:text-danger-400">{{ $row['days_over_90'] }}</td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums whitespace-nowrap">{{ $row['total'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="px-4 py-4 text-left text-gray-600 dark:text-gray-400" colspan="7">
                                    Tidak ada utang supplier yang belum dibayar.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-gray-200 bg-gray-50/75 font-semibold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <td class="px-4 py-3 text-left">Total Keseluruhan</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->payablesAgingData['totals']['current'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->payablesAgingData['totals']['days_1_30'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->payablesAgingData['totals']['days_31_60'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->payablesAgingData['totals']['days_61_90'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-danger-600 dark:text-danger-400">{{ $this->payablesAgingData['totals']['days_over_90'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $this->payablesAgingData['totals']['total'] }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
