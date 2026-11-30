<!-- Laundry counter intake page built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Confirmation receipt panel displayed after an intake order is saved -->
    @if ($this->createdReceipt !== null)
        <x-filament::section
            heading="Nota Cucian Berhasil Diterbitkan"
            description="Bagikan tautan pembayaran atau langsung pantau progres cucian pada papan operasional laundry."
            icon="heroicon-o-check-badge"
        >
            <x-slot name="afterHeader">
                <div class="flex flex-wrap items-center gap-2">
                    <x-filament::badge color="info">
                        {{ $this->createdReceipt['stage_name'] }}
                    </x-filament::badge>
                    <x-filament::badge :color="$this->createdReceipt['payment_status_color']">
                        {{ $this->createdReceipt['payment_status_label'] }}
                    </x-filament::badge>
                </div>
            </x-slot>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-filament::fieldset label="Nomor Nota">
                    <p class="pt-1 font-mono text-base font-bold text-gray-950 dark:text-white">
                        {{ $this->createdReceipt['order_number'] }}
                    </p>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                        Estimasi Selesai: {{ $this->createdReceipt['estimated_ready_label'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Pelanggan">
                    <p class="pt-1 text-base font-semibold text-gray-950 dark:text-white">
                        {{ $this->createdReceipt['customer_name'] }}
                    </p>
                    <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                        WA: {{ $this->createdReceipt['customer_phone'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Total &amp; Terbayar">
                    <p class="pt-1 text-base font-semibold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->createdReceipt['formatted_grand_total'] }}
                    </p>
                    <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                        Dibayar: {{ $this->createdReceipt['formatted_paid_amount'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Sisa Tagihan">
                    <p class="pt-1 text-base font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->createdReceipt['formatted_remaining_balance'] }}
                    </p>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                        @if ($this->createdReceipt['has_remaining_balance'])
                            Menunggu pelunasan
                        @else
                            Sudah lunas
                        @endif
                    </p>
                </x-filament::fieldset>
            </div>

            <!-- Copyable customer payment URL and operational navigation buttons -->
            <div x-data="{ copied: false }" class="mt-6 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                <p class="text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                    Tautan Pembayaran Pelanggan
                </p>
                <p class="mt-1 break-all font-mono text-xs text-gray-900 dark:text-gray-100">
                    {{ $this->createdReceipt['pay_url'] }}
                </p>

                @if ($this->createdReceipt['byog_snap_url'] !== null)
                    <div class="mt-3 rounded-lg border border-primary-200 bg-primary-50 p-3 dark:border-primary-500/30 dark:bg-primary-950/30">
                        <p class="text-xs font-medium text-primary-700 dark:text-primary-300">
                            Tautan Midtrans Snap (BYOG Tenant):
                        </p>
                        <a
                            href="{{ $this->createdReceipt['byog_snap_url'] }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="mt-1 block break-all font-mono text-xs underline text-primary-700 dark:text-primary-300"
                        >
                            {{ $this->createdReceipt['byog_snap_url'] }}
                        </a>
                    </div>
                @endif

                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <x-filament::button
                        type="button"
                        size="sm"
                        color="primary"
                        icon="heroicon-m-clipboard-document"
                        x-on:click="navigator.clipboard?.writeText(@js($this->createdReceipt['pay_url'])); copied = true; setTimeout(() => copied = false, 2000)"
                    >
                        <span x-show="! copied">Salin Link Pembayaran</span>
                        <span x-show="copied" x-cloak>Tersalin!</span>
                    </x-filament::button>

                    <x-filament::button
                        tag="a"
                        :href="$this->createdReceipt['pay_url']"
                        target="_blank"
                        rel="noopener noreferrer"
                        size="sm"
                        color="gray"
                        icon="heroicon-m-arrow-top-right-on-square"
                    >
                        Buka Link Bayar
                    </x-filament::button>

                    @if ($this->createdReceipt['can_generate_byog_snap'])
                        <x-filament::button
                            type="button"
                            wire:click="generateByogSnapForCreatedOrder"
                            size="sm"
                            color="info"
                            icon="heroicon-m-qr-code"
                        >
                            Buat Midtrans Snap (BYOG)
                        </x-filament::button>
                    @endif

                    <x-filament::button
                        tag="a"
                        :href="$this->queueBoardUrl"
                        size="sm"
                        color="success"
                        icon="heroicon-m-queue-list"
                    >
                        Lihat di Antrean Laundry
                    </x-filament::button>

                    <x-filament::button
                        type="button"
                        wire:click="startNewIntake"
                        size="sm"
                        color="gray"
                        icon="heroicon-m-plus-circle"
                    >
                        Input Cucian Baru
                    </x-filament::button>
                </div>
            </div>
        </x-filament::section>
    @endif

    <!-- Live financial summary strip computed via bcmath -->
    <x-filament::section
        heading="Ringkasan Tagihan Sementara"
        description="Total biaya dihitung otomatis berdasarkan berat/jumlah layanan, voucher, dan pajak tenant."
    >
        @if ($this->pricingPreview['voucher_error'] !== null)
            <div class="mb-4 rounded-lg border border-danger-200 bg-danger-50 px-3 py-2 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-950/30 dark:text-danger-300">
                {{ $this->pricingPreview['voucher_error'] }}
            </div>
        @endif

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-filament::fieldset label="Subtotal Layanan">
                <p class="pt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">
                    {{ $this->pricingPreview['formatted_subtotal'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Diskon &amp; Voucher">
                <p class="pt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">
                    {{ $this->pricingPreview['formatted_discount'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Pajak">
                <p class="pt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">
                    {{ $this->pricingPreview['formatted_tax'] }}
                </p>
            </x-filament::fieldset>

            <x-filament::fieldset label="Grand Total">
                <p class="pt-1 text-xl font-bold tabular-nums text-primary-600 dark:text-primary-400">
                    {{ $this->pricingPreview['formatted_grand_total'] }}
                </p>
            </x-filament::fieldset>
        </div>
    </x-filament::section>

    <!-- Native Filament 5 intake form schema -->
    <form id="laundry-intake-form" wire:submit="submitIntake">
        {{ $this->form }}
    </form>
</x-filament-panels::page>

