<!-- Tenant active modules, dual-mode bundle/add-on checkout, and subscription history built with native Filament 5 Blade components -->
<x-filament-panels::page>
    @include('platform::components.midtrans-snap-assets')

    <div
        x-data="{
            loadingSnap: false,
            snapError: null,
            async launchSnap(payload) {
                const helper = window.erpMidtransSnap;
                if (! helper || typeof helper.open !== 'function') {
                    this.snapError = 'Helper Midtrans Snap belum siap. Muat ulang halaman atau gunakan Buka Halaman Pembayaran Midtrans.';
                    return;
                }
                await helper.open({
                    snapToken: payload?.snapToken || '',
                    clientKey: payload?.clientKey || '',
                    snapJsUrl: payload?.snapJsUrl || '',
                    paymentUrl: payload?.paymentUrl || '',
                    onSuccess: () => { $wire.refreshLatestCheckoutStatus(); },
                    onPending: () => { $wire.refreshLatestCheckoutStatus(); },
                    onError: () => { $wire.refreshLatestCheckoutStatus(); },
                    onClose: () => {},
                    onErrorMessage: (message) => { this.snapError = message; },
                    onLoadingChange: (loading) => { this.loadingSnap = loading; }
                });
            },
            reopenFromButton(buttonEl) {
                if (! buttonEl) return;
                this.launchSnap({
                    snapToken: buttonEl.dataset.snapToken || '',
                    clientKey: buttonEl.dataset.clientKey || '',
                    snapJsUrl: buttonEl.dataset.snapJsUrl || '',
                    paymentUrl: buttonEl.dataset.paymentUrl || ''
                });
            },
            handleSnapEvent(detail) {
                const payload = Array.isArray(detail) ? (detail[0] ?? {}) : (detail ?? {});
                this.launchSnap(payload);
            }
        }"
        x-on:open-midtrans-snap.window="handleSnapEvent($event.detail)"
        class="space-y-6"
    >
    <!-- Dual-mode checkout payment instruction banner for Snap, Core API QRIS, or Core API Virtual Account -->
    @if ($this->latestCheckout !== null)
        <x-filament::section
            heading="Instruksi Pembayaran Langganan"
            :description="$this->latestCheckout['payment_channel_label'] . ' • No. Tagihan ' . $this->latestCheckout['order_number']"
            icon="heroicon-o-credit-card"
        >
            <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
                <x-filament::fieldset label="Nomor Tagihan">
                    <p class="font-mono text-sm font-semibold text-gray-950 dark:text-white">
                        {{ $this->latestCheckout['order_number'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Item &amp; Durasi">
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">
                        {{ $this->latestCheckout['item_name'] }} ({{ $this->latestCheckout['duration_label'] }})
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Total Tagihan">
                    <p class="text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $this->latestCheckout['formatted_amount'] }}
                    </p>
                </x-filament::fieldset>

                <x-filament::fieldset label="Status">
                    <x-filament::badge :color="$this->latestCheckout['status_color']">
                        {{ $this->latestCheckout['status_label'] }}
                    </x-filament::badge>
                </x-filament::fieldset>
            </div>

            @if ($this->latestCheckout['status_value'] === 'pending')
                <!-- Inline Snap script load warning when browser blocks pop-up or key is missing -->
                <div
                    x-show="snapError"
                    x-cloak
                    class="mt-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300"
                >
                    <span x-text="snapError"></span>
                </div>

                <!-- Snap mode: interactive Snap.js pop-up trigger plus fallback Midtrans redirect link -->
                @if ($this->latestCheckout['payment_mode'] === 'snap')
                    <div class="mt-4 flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
                        @if ($this->latestCheckout['snap_token'] !== '')
                            <x-filament::button
                                type="button"
                                data-snap-token="{{ $this->latestCheckout['snap_token'] }}"
                                data-client-key="{{ $this->latestCheckout['snap_client_key'] }}"
                                data-snap-js-url="{{ $this->latestCheckout['snap_js_url'] }}"
                                data-payment-url="{{ $this->latestCheckout['payment_url'] }}"
                                x-on:click.prevent="reopenFromButton($el)"
                                x-bind:disabled="loadingSnap"
                                icon="heroicon-m-credit-card"
                                color="primary"
                            >
                                <span x-show="! loadingSnap">Bayar via Snap Pop-up</span>
                                <span x-show="loadingSnap" x-cloak>Memuat Midtrans...</span>
                            </x-filament::button>
                        @endif

                        @if ($this->latestCheckout['payment_url'] !== '')
                            <x-filament::button
                                tag="a"
                                :href="$this->latestCheckout['payment_url']"
                                target="_blank"
                                rel="noopener noreferrer"
                                icon="heroicon-m-arrow-top-right-on-square"
                                color="gray"
                            >
                                Buka Halaman Pembayaran Midtrans
                            </x-filament::button>
                        @endif

                        <x-filament::button
                            type="button"
                            wire:click="refreshLatestCheckoutStatus"
                            icon="heroicon-m-arrow-path"
                            color="gray"
                        >
                            Cek Status Pembayaran
                        </x-filament::button>
                    </div>
                @elseif ($this->latestCheckout['payment_channel'] === 'qris')
                    <!-- Core API QRIS instructions displaying QR image, payload string, and expiry -->
                    <div class="mt-4 grid grid-cols-1 gap-4 border-t border-gray-200 pt-4 md:grid-cols-12 dark:border-white/10">
                        @if ($this->latestCheckout['qris_url'] !== '')
                            <div class="flex flex-col items-center justify-center rounded-xl border border-gray-200 bg-white p-4 md:col-span-4 dark:border-white/10 dark:bg-gray-900">
                                <img
                                    src="{{ $this->latestCheckout['qris_url'] }}"
                                    alt="QRIS Pembayaran {{ $this->latestCheckout['order_number'] }}"
                                    class="h-44 w-44 rounded-lg object-contain"
                                />
                                <p class="mt-2 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                    Berlaku hingga: {{ $this->latestCheckout['expires_at_label'] }}
                                </p>
                            </div>
                        @endif

                        <div class="flex flex-col justify-between gap-4 {{ $this->latestCheckout['qris_url'] !== '' ? 'md:col-span-8' : 'md:col-span-12' }}">
                            <x-filament::fieldset label="Kode String QRIS &amp; Batas Waktu">
                                <p class="break-all font-mono text-xs text-gray-700 dark:text-gray-300">
                                    {{ $this->latestCheckout['qris_string'] }}
                                </p>
                                <p class="mt-2 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                    Batas Waktu Bayar: {{ $this->latestCheckout['expires_at_label'] }}
                                </p>
                            </x-filament::fieldset>

                            <div class="flex flex-wrap items-center justify-end gap-3">
                                <x-filament::button
                                    type="button"
                                    wire:click="refreshLatestCheckoutStatus"
                                    icon="heroicon-m-arrow-path"
                                    color="primary"
                                >
                                    Cek Status Pembayaran
                                </x-filament::button>
                            </div>
                        </div>
                    </div>
                @else
                    <!-- Core API Bank Virtual Account instructions displaying bank name, VA number with quick copy, and expiry -->
                    <div
                        x-data="{ copied: false }"
                        class="mt-4 space-y-4 border-t border-gray-200 pt-4 dark:border-white/10"
                    >
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                            <x-filament::fieldset label="Bank Virtual Account">
                                <p class="text-base font-bold text-gray-950 dark:text-white">
                                    {{ $this->latestCheckout['va_bank'] }} Virtual Account
                                </p>
                            </x-filament::fieldset>

                            <x-filament::fieldset label="Nomor Virtual Account">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="font-mono text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                        {{ $this->latestCheckout['va_number'] }}
                                    </p>
                                    <x-filament::button
                                        type="button"
                                        size="xs"
                                        color="gray"
                                        icon="heroicon-m-clipboard-document"
                                        data-copy-value="{{ $this->latestCheckout['va_number'] }}"
                                        x-on:click.prevent="navigator.clipboard?.writeText($el.dataset.copyValue || ''); copied = true; setTimeout(() => copied = false, 2000)"
                                    >
                                        <span x-show="! copied">Salin</span>
                                        <span x-show="copied" x-cloak>Tersalin</span>
                                    </x-filament::button>
                                </div>
                            </x-filament::fieldset>

                            <x-filament::fieldset label="Batas Waktu Bayar">
                                <p class="text-sm font-medium tabular-nums text-gray-950 dark:text-white">
                                    {{ $this->latestCheckout['expires_at_label'] }}
                                </p>
                            </x-filament::fieldset>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <x-filament::button
                                type="button"
                                wire:click="refreshLatestCheckoutStatus"
                                icon="heroicon-m-arrow-path"
                                color="primary"
                            >
                                Cek Status Pembayaran
                            </x-filament::button>
                        </div>
                    </div>
                @endif
            @endif
        </x-filament::section>
    @endif

    <!-- Subscribed modules section showing current status, expiration, and renewal trigger -->
    <x-filament::section
        heading="Subscribed Modules"
        description="Modules currently provisioned for your workspace along with their subscription status."
        icon="heroicon-o-check-badge"
    >
        @if (count($this->ownedModules) === 0)
            <!-- Empty state notice when no modules are assigned yet -->
            <p class="text-sm text-gray-600 dark:text-gray-400">
                No modules are currently assigned to this company.
            </p>
        @else
            <!-- Owned module entitlement cards grid -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->ownedModules as $module)
                    <x-filament::fieldset :label="$module['name']">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                {{ $module['slug'] }}
                            </span>
                            <x-filament::badge :color="$module['status_color']">
                                {{ $module['status_label'] }}
                            </x-filament::badge>
                        </div>

                        <div class="mt-3 flex items-center justify-between text-sm text-gray-700 dark:text-gray-300">
                            <span>Expires</span>
                            <span class="font-medium text-gray-950 dark:text-white">
                                {{ $module['expires_at_label'] }}
                            </span>
                        </div>

                        <div class="mt-2 flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                            <span>Tarif Bulanan</span>
                            <span class="font-semibold tabular-nums text-gray-900 dark:text-white">
                                {{ $module['formatted_monthly_price'] }}
                            </span>
                        </div>

                        <div class="mt-4 flex justify-end">
                            <x-filament::button
                                wire:click="mountAction('checkoutModule', { moduleId: {{ $module['module_id'] }} })"
                                size="xs"
                                color="gray"
                                icon="heroicon-m-arrow-path"
                            >
                                Perpanjang
                            </x-filament::button>
                        </div>
                    </x-filament::fieldset>
                @endforeach
            </div>
        @endif
    </x-filament::section>

    <!-- Industry bundle catalog section with dual-mode checkout modal -->
    <x-filament::section
        heading="Katalog Paket Bundle"
        description="Berlangganan atau perpanjang paket industri lengkap dalam satu tagihan Midtrans."
        icon="heroicon-o-rectangle-stack"
    >
        @if (count($this->availableBundles) === 0)
            <p class="text-sm text-gray-600 dark:text-gray-400">
                Belum ada paket bundle aktif yang tersedia.
            </p>
        @else
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->availableBundles as $bundle)
                    <x-filament::fieldset :label="$bundle['name']">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                {{ $bundle['module_count'] }} modul
                            </span>
                            <x-filament::badge color="primary">
                                <span class="tabular-nums">{{ $bundle['formatted_monthly_price'] }} / bln</span>
                            </x-filament::badge>
                        </div>

                        <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">
                            {{ $bundle['module_names_text'] }}
                        </p>

                        <p class="mt-2 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                            Tahunan: {{ $bundle['formatted_annual_price'] }} / thn
                        </p>

                        <div class="mt-4 flex justify-end">
                            <x-filament::button
                                wire:click="mountAction('checkoutBundle', { bundleId: {{ $bundle['id'] }} })"
                                size="xs"
                                color="primary"
                                icon="heroicon-m-shopping-cart"
                            >
                                Berlangganan / Perpanjang
                            </x-filament::button>
                        </div>
                    </x-filament::fieldset>
                @endforeach
            </div>
        @endif
    </x-filament::section>

    <!-- Unowned add-on modules catalog section showing pricing, prerequisites, and checkout trigger -->
    <x-filament::section
        heading="Available Add-On Modules"
        description="Expand your workspace with additional capabilities billed monthly."
        icon="heroicon-o-squares-plus"
    >
        @if (count($this->availableAddOns) === 0)
            <!-- Notice when tenant already owns every module in the catalog -->
            <p class="text-sm text-gray-600 dark:text-gray-400">
                All available SaaS modules are already included in your workspace.
            </p>
        @else
            <!-- Add-on catalog cards grid -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->availableAddOns as $addon)
                    <x-filament::fieldset :label="$addon['name']">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                {{ $addon['required_modules_text'] }}
                            </span>
                            <x-filament::badge color="gray">
                                <span class="tabular-nums">{{ $addon['formatted_monthly_price'] }} / mo</span>
                            </x-filament::badge>
                        </div>

                        <div class="mt-4 flex justify-end">
                            <x-filament::button
                                wire:click="mountAction('checkoutModule', { moduleId: {{ $addon['module_id'] }} })"
                                size="xs"
                                color="primary"
                                icon="heroicon-m-plus"
                            >
                                Berlangganan / Perpanjang
                            </x-filament::button>
                        </div>
                    </x-filament::fieldset>
                @endforeach
            </div>
        @endif
    </x-filament::section>

    <!-- Tenant-isolated subscription invoice history table -->
    <x-filament::section
        heading="Riwayat Tagihan Langganan"
        description="Daftar tagihan paket dan modul milik perusahaan ini beserta instruksi pembayarannya."
        icon="heroicon-o-receipt-percent"
    >
        @if (count($this->subscriptionHistory) === 0)
            <p class="text-sm text-gray-600 dark:text-gray-400">
                Belum ada riwayat tagihan langganan.
            </p>
        @else
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                <table class="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                    <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wider text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        <tr>
                            <th class="px-4 py-3">No. Tagihan</th>
                            <th class="px-4 py-3">Item</th>
                            <th class="px-4 py-3">Metode</th>
                            <th class="px-4 py-3">Durasi</th>
                            <th class="px-4 py-3 text-right">Nominal</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Tanggal</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($this->subscriptionHistory as $subscription)
                            <tr>
                                <td class="px-4 py-3 font-mono text-xs font-semibold text-gray-950 dark:text-white">
                                    {{ $subscription['order_number'] }}
                                </td>
                                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">
                                    {{ $subscription['item_label'] }}
                                </td>
                                <td class="px-4 py-3 text-xs font-medium text-gray-600 dark:text-gray-300">
                                    {{ $subscription['payment_channel_label'] }}
                                </td>
                                <td class="px-4 py-3 tabular-nums text-gray-600 dark:text-gray-400">
                                    {{ $subscription['duration_label'] }}
                                </td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums text-gray-950 dark:text-white">
                                    {{ $subscription['formatted_amount'] }}
                                </td>
                                <td class="px-4 py-3">
                                    <x-filament::badge :color="$subscription['status_color']">
                                        {{ $subscription['status_label'] }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-4 py-3 text-xs tabular-nums text-gray-600 dark:text-gray-400">
                                    {{ $subscription['created_at_label'] }}
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if ($subscription['has_instructions'])
                                        <x-filament::button
                                            type="button"
                                            wire:click="showSubscriptionPayment({{ $subscription['id'] }})"
                                            size="xs"
                                            color="primary"
                                            icon="heroicon-m-credit-card"
                                        >
                                            Bayar Sekarang / Lihat Instruksi
                                        </x-filament::button>
                                    @else
                                        <span class="text-xs text-gray-400">-</span>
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
</x-filament-panels::page>
