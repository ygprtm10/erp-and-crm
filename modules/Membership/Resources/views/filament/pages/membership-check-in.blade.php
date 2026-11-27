<!-- Frontdesk member check-in desk built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Today's operational summary metrics across four native Filament fieldsets -->
    <x-filament::section
        heading="Ringkasan Operasional Hari Ini"
        description="Pantau kunjungan masuk, jumlah member aktif, status cuti, dan langganan yang segera berakhir."
    >
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
            <x-filament::fieldset label="Check-In Hari Ini">
                <p class="pt-1 text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                    {{ $this->summaryMetrics['today_checkins'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Member Aktif">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->summaryMetrics['active_members'] }}
                    </p>
                    <x-filament::badge color="success">Aktif</x-filament::badge>
                </div>
            </x-filament::fieldset>

            <x-filament::fieldset label="Sedang Freeze">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->summaryMetrics['frozen_members'] }}
                    </p>
                    <x-filament::badge color="info">Cuti</x-filament::badge>
                </div>
            </x-filament::fieldset>

            <x-filament::fieldset label="Akan Habis &lt;= 7 Hari">
                <div class="flex items-center justify-between gap-2 pt-1">
                    <p class="text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">
                        {{ $this->summaryMetrics['expiring_soon'] }}
                    </p>
                    <x-filament::badge color="warning">Perlu Follow-Up</x-filament::badge>
                </div>
            </x-filament::fieldset>
        </div>
    </x-filament::section>

    <!-- Two-column workspace separating QR scan input and today's live check-in list -->
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
        <!-- Left column: quick QR / member code scanner form and latest verification outcome -->
        <div class="space-y-6 lg:col-span-5">
            <form id="membership-checkin-form" wire:submit="submitCheckIn">
                {{ $this->form }}
            </form>

            @if ($this->lastCheckInResult !== null)
                <x-filament::section
                    :heading="$this->lastCheckInResult['headline']"
                    :description="$this->lastCheckInResult['message']"
                >
                    <x-slot name="afterHeader">
                        <x-filament::badge :color="$this->lastCheckInResult['success'] ? 'success' : 'danger'">
                            {{ $this->lastCheckInResult['status_label'] }}
                        </x-filament::badge>
                    </x-slot>

                    <!-- Pre-formatted member verification details from MembershipCheckInPage -->
                    <div class="space-y-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <x-filament::fieldset label="Nama Member">
                                <p class="pt-1 text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $this->lastCheckInResult['member_name'] }}
                                </p>
                            </x-filament::fieldset>

                            <x-filament::fieldset label="Kode Member">
                                <p class="pt-1 font-mono text-sm font-medium text-gray-950 dark:text-white">
                                    {{ $this->lastCheckInResult['member_code'] }}
                                </p>
                            </x-filament::fieldset>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <x-filament::fieldset label="Paket">
                                <p class="pt-1 text-sm text-gray-700 dark:text-gray-300">
                                    {{ $this->lastCheckInResult['plan_name'] }}
                                </p>
                            </x-filament::fieldset>

                            <x-filament::fieldset label="Waktu Proses">
                                <p class="pt-1 text-sm tabular-nums text-gray-700 dark:text-gray-300">
                                    {{ $this->lastCheckInResult['checked_in_at'] }}
                                </p>
                            </x-filament::fieldset>
                        </div>

                        <x-filament::fieldset label="Sisa Masa Berlaku / Kuota">
                            <p class="pt-1 text-sm font-medium tabular-nums text-gray-950 dark:text-white">
                                {{ $this->lastCheckInResult['remaining_summary'] }}
                            </p>
                        </x-filament::fieldset>
                    </div>
                </x-filament::section>
            @endif
        </div>

        <!-- Right column: today's member check-ins with quick check-out action -->
        <div class="lg:col-span-7">
            <x-filament::section
                heading="Daftar Kunjungan Hari Ini"
                description="Daftar member yang melakukan check-in hari ini beserta status kehadiran di lokasi."
            >
                @if (count($this->todayVisits) === 0)
                    <p class="py-6 text-sm text-gray-600 dark:text-gray-400">
                        Belum ada member yang melakukan check-in hari ini.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Member</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">Paket</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Jam Masuk</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Status</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400 whitespace-nowrap">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($this->todayVisits as $visit)
                                    <tr class="text-gray-950 dark:text-white">
                                        <td class="px-4 py-3 text-left">
                                            <p class="font-medium">{{ $visit['member_name'] }}</p>
                                            <p class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $visit['member_code'] }}</p>
                                        </td>
                                        <td class="px-4 py-3 text-left text-gray-700 dark:text-gray-300">
                                            <p>{{ $visit['plan_name'] }}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $visit['method_label'] }}</p>
                                        </td>
                                        <td class="px-4 py-3 text-left tabular-nums whitespace-nowrap">
                                            {{ $visit['checked_in_time'] }}
                                        </td>
                                        <td class="px-4 py-3 text-left whitespace-nowrap">
                                            @if ($visit['is_in_facility'])
                                                <x-filament::badge color="success">Masih di Lokasi</x-filament::badge>
                                            @else
                                                <x-filament::badge color="gray">Keluar {{ $visit['checked_out_time'] }}</x-filament::badge>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-right whitespace-nowrap">
                                            @if ($visit['is_in_facility'])
                                                <x-filament::button
                                                    wire:click="checkOutVisit({{ $visit['id'] }})"
                                                    size="sm"
                                                    color="warning"
                                                    icon="heroicon-m-arrow-left-on-rectangle"
                                                >
                                                    Check-Out
                                                </x-filament::button>
                                            @else
                                                <span class="text-xs text-gray-500 dark:text-gray-400">Selesai</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>

