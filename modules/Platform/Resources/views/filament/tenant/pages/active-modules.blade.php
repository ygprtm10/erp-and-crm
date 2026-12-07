<!-- Kledo-style Tenant Billing & Subscription page built strictly with native Filament 5 Blade components (Zero PHP in Blade) -->
<x-filament-panels::page>
    @include('platform::components.midtrans-snap-assets')

    <div
        x-data="{
            loadingSnap: false,
            snapError: null,
            async launchSnap(payload) {
                const helper = window.erpMidtransSnap;
                if (! helper || typeof helper.open !== 'function') {
                    this.snapError = 'Helper Midtrans Snap belum siap. Muat ulang halaman atau gunakan Buka Halaman Pembayaran.';
                    return;
                }
                this.snapError = null;
                await helper.open({
                    snapToken: payload?.snapToken || '',
                    clientKey: payload?.clientKey || '',
                    snapJsUrl: payload?.snapJsUrl || '',
                    paymentUrl: payload?.paymentUrl || '',
                    onSuccess: () => { $wire.refreshLatestCheckoutStatus(); },
                    onPending: () => { $wire.refreshLatestCheckoutStatus(); },
                    onError: () => { $wire.refreshLatestCheckoutStatus(); },
                    onClose: () => { $wire.refreshLatestCheckoutStatus(); },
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
        @if ($this->viewMode === 'catalog')
            <!-- Mode A: Active subscription hero summary card -->
            <x-filament::section>
                <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                    <!-- Left side: active plan identity, status badge, validity period, and friendly active module pills -->
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <h2 class="text-xl font-bold tracking-tight text-gray-950 dark:text-white">
                                {{ $this->billingOverview['hero']['plan_title'] }}
                            </h2>
                            <x-filament::badge :color="$this->billingOverview['hero']['status_color']">
                                {{ $this->billingOverview['hero']['status_label'] }}
                            </x-filament::badge>
                        </div>

                        <p class="text-sm tabular-nums text-gray-600 dark:text-gray-400">
                            {{ $this->billingOverview['hero']['expiry_summary'] }}
                        </p>

                        <!-- Active module pills displayed with human-readable Indonesian names only -->
                        <div class="flex flex-wrap items-center gap-2 pt-1">
                            @foreach ($this->billingOverview['hero']['active_module_pills'] as $pillName)
                                <span class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-medium text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                                    <x-filament::icon
                                        icon="heroicon-m-check-circle"
                                        class="h-3.5 w-3.5 text-success-600 dark:text-success-400"
                                    />
                                    <span>{{ $pillName }}</span>
                                </span>
                            @endforeach
                        </div>
                    </div>

                    <!-- Right side: quick upgrade/renewal CTA and pending invoice indicator -->
                    <div class="flex shrink-0 flex-col items-stretch gap-3 sm:items-end">
                        <x-filament::button
                            type="button"
                            wire:click="quickUpgradeOrRenew"
                            color="primary"
                            icon="heroicon-m-sparkles"
                        >
                            Upgrade / Perpanjang Paket
                        </x-filament::button>

                        @if ($this->billingOverview['hero']['pending_count'] > 0)
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-warning-200 bg-warning-50/80 px-3.5 py-2.5 text-xs dark:border-warning-500/30 dark:bg-warning-500/10">
                                <div class="space-y-0.5">
                                    <p class="font-semibold text-warning-800 dark:text-warning-300">
                                        {{ $this->billingOverview['hero']['pending_count'] }} tagihan menunggu bayar
                                    </p>
                                    @if ($this->billingOverview['hero']['latest_pending_order_number'])
                                        <p class="font-mono text-[11px] text-warning-700 dark:text-warning-400">
                                            {{ $this->billingOverview['hero']['latest_pending_order_number'] }}
                                        </p>
                                    @endif
                                </div>
                                <x-filament::button
                                    type="button"
                                    wire:click="resumeLatestPendingSubscription"
                                    size="xs"
                                    color="warning"
                                    icon="heroicon-m-credit-card"
                                >
                                    Bayar Tagihan Tertunda
                                </x-filament::button>
                            </div>
                        @endif
                    </div>
                </div>
            </x-filament::section>

            <!-- Mode A: Native Filament 3-tab navigation bar -->
            <x-filament::tabs label="Navigasi Billing dan Langganan">
                <x-filament::tabs.item
                    :active="$this->activeTab === 'plans'"
                    wire:click="selectTab('plans')"
                    icon="heroicon-m-rectangle-stack"
                >
                    Paket Langganan
                </x-filament::tabs.item>

                <x-filament::tabs.item
                    :active="$this->activeTab === 'addons'"
                    wire:click="selectTab('addons')"
                    icon="heroicon-m-squares-plus"
                >
                    Modul Add-On
                </x-filament::tabs.item>

                <x-filament::tabs.item
                    :active="$this->activeTab === 'history'"
                    wire:click="selectTab('history')"
                    icon="heroicon-m-receipt-percent"
                >
                    Riwayat Tagihan

                    @if ($this->billingOverview['hero']['pending_count'] > 0)
                        <x-slot name="badge">
                            {{ $this->billingOverview['hero']['pending_count'] }}
                        </x-slot>
                    @endif
                </x-filament::tabs.item>
            </x-filament::tabs>

            @if ($this->activeTab === 'plans')
                <!-- Tab 1: Plan catalog with monthly vs yearly toggle and equal-height 3-column plan cards -->
                <div class="space-y-6">
                    <!-- Billing cycle toggle bar with computed yearly savings badge -->
                    <div class="flex flex-col items-start justify-between gap-4 rounded-xl border border-gray-200 bg-white px-5 py-4 sm:flex-row sm:items-center dark:border-white/10 dark:bg-gray-900">
                        <div>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                                Pilih Paket Sesuai Skala Usaha Anda
                            </h3>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                Seluruh paket terintegrasi dengan pembayaran otomatis Midtrans dan dapat di-upgrade kapan saja.
                            </p>
                        </div>

                        <div class="inline-flex items-center gap-1 rounded-xl border border-gray-200 bg-gray-100 p-1 dark:border-white/10 dark:bg-white/5">
                            <button
                                type="button"
                                wire:click="setCatalogBillingCycle('monthly')"
                                class="rounded-lg px-3.5 py-2 text-xs font-semibold transition {{ $this->catalogBillingCycle === 'monthly' ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' : 'text-gray-600 hover:text-gray-950 dark:text-gray-400 dark:hover:text-white' }}"
                            >
                                Bulanan
                            </button>

                            <button
                                type="button"
                                wire:click="setCatalogBillingCycle('yearly')"
                                class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-xs font-semibold transition {{ $this->catalogBillingCycle === 'yearly' ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' : 'text-gray-600 hover:text-gray-950 dark:text-gray-400 dark:hover:text-white' }}"
                            >
                                <span>Tahunan</span>
                                @if ($this->billingOverview['max_yearly_savings_percent'] > 0)
                                    <x-filament::badge color="success" size="sm">
                                        Hemat hingga {{ $this->billingOverview['max_yearly_savings_percent'] }}%
                                    </x-filament::badge>
                                @endif
                            </button>
                        </div>
                    </div>

                    <!-- Equal-height 3-column Starter / Pro / Elite pricing cards -->
                    @if (count($this->billingOverview['plans']) === 0)
                        <x-filament::section>
                            <p class="text-sm text-gray-600 dark:text-gray-400">
                                Belum ada paket langganan aktif yang tersedia saat ini.
                            </p>
                        </x-filament::section>
                    @else
                        <div class="grid grid-cols-1 items-stretch gap-6 md:grid-cols-3">
                            @foreach ($this->billingOverview['plans'] as $plan)
                                <div
                                    wire:key="billing-plan-{{ $plan['id'] }}"
                                    class="flex h-full flex-col justify-between rounded-2xl border p-6 transition {{ $plan['is_popular'] ? 'border-primary-500 bg-white ring-1 ring-primary-500 dark:border-primary-400 dark:bg-gray-900 dark:ring-primary-400' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }}"
                                >
                                    <!-- Top content: header, price block, and concrete feature checklist -->
                                    <div class="space-y-5">
                                        <!-- Plan header with semantic status and popularity badges -->
                                        <div class="space-y-2">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <h4 class="text-lg font-bold text-gray-950 dark:text-white">
                                                    Paket {{ $plan['name'] }}
                                                </h4>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    @if (! empty($plan['promo_badge']))
                                                        <x-filament::badge color="warning" size="sm">
                                                            {{ $plan['promo_badge'] }}
                                                        </x-filament::badge>
                                                    @endif
                                                    @if (! empty($plan['badge_label']))
                                                        <x-filament::badge color="primary" size="sm">
                                                            {{ $plan['badge_label'] }}
                                                        </x-filament::badge>
                                                    @elseif ($plan['is_popular'])
                                                        <x-filament::badge color="primary" size="sm">
                                                            Paling Populer
                                                        </x-filament::badge>
                                                    @endif
                                                    @if ($plan['is_current'])
                                                        <x-filament::badge color="success" size="sm">
                                                            Paket Saat Ini
                                                        </x-filament::badge>
                                                    @endif
                                                </div>
                                            </div>

                                            <p class="text-xs leading-relaxed text-gray-600 dark:text-gray-400">
                                                {{ $plan['description'] }}
                                            </p>
                                        </div>

                                        <!-- Dynamic monthly vs yearly pricing block with strikethrough promo support -->
                                        <div class="border-y border-gray-100 py-4 dark:border-white/10">
                                            @if ($this->catalogBillingCycle === 'yearly')
                                                @if (! empty($plan['has_active_yearly_promo']))
                                                    <p class="text-xs tabular-nums text-gray-400 line-through dark:text-gray-500">
                                                        {{ $plan['yearly_normal_formatted'] }} / tahun
                                                    </p>
                                                @endif
                                                <div class="flex items-baseline gap-1.5 tabular-nums">
                                                    <span class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">
                                                        {{ $plan['yearly_price_formatted'] }}
                                                    </span>
                                                    @if (! $plan['is_free_yearly'])
                                                        <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                                            / tahun
                                                        </span>
                                                    @endif
                                                </div>

                                                @if (! $plan['is_free_yearly'])
                                                    <p class="mt-1.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                                        Setara {{ $plan['yearly_monthly_equivalent_formatted'] }} / bulan
                                                        @if ($plan['has_yearly_discount'])
                                                            <span class="font-semibold text-success-600 dark:text-success-400">
                                                                &bull; Hemat {{ $plan['yearly_discount_formatted'] }}
                                                            </span>
                                                        @endif
                                                    </p>
                                                @endif
                                            @else
                                                @if (! empty($plan['has_active_monthly_promo']))
                                                    <p class="text-xs tabular-nums text-gray-400 line-through dark:text-gray-500">
                                                        {{ $plan['monthly_normal_formatted'] }} / bulan
                                                    </p>
                                                @endif
                                                <div class="flex items-baseline gap-1.5 tabular-nums">
                                                    <span class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">
                                                        {{ $plan['monthly_price_formatted'] }}
                                                    </span>
                                                    @if (! $plan['is_free_monthly'])
                                                        <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                                            / bulan
                                                        </span>
                                                    @endif
                                                </div>

                                                @if (! $plan['is_free_yearly'] && $plan['has_yearly_discount'])
                                                    <p class="mt-1.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                                        Tagihan tahunan {{ $plan['yearly_price_formatted'] }} (hemat {{ $plan['yearly_savings_percent'] }}%)
                                                    </p>
                                                @endif
                                            @endif
                                        </div>

                                        <!-- Concrete centralized feature checklist synchronized from Backoffice -->
                                        <ul class="space-y-2.5 text-sm">
                                            @foreach ($plan['feature_items'] as $featureItem)
                                                <li class="flex items-start gap-2.5 {{ $featureItem['included'] ? 'text-gray-700 dark:text-gray-300' : 'text-gray-400 line-through dark:text-gray-500' }}">
                                                    @if ($featureItem['included'])
                                                        <x-filament::icon
                                                            icon="heroicon-m-check-circle"
                                                            class="mt-0.5 h-4 w-4 shrink-0 text-success-600 dark:text-success-400"
                                                        />
                                                    @else
                                                        <x-filament::icon
                                                            icon="heroicon-m-x-circle"
                                                            class="mt-0.5 h-4 w-4 shrink-0 text-gray-400 dark:text-gray-600"
                                                        />
                                                    @endif
                                                    <span class="leading-snug">{{ $featureItem['label'] }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>

                                    <!-- Bottom-aligned full-width action CTA -->
                                    <div class="mt-6 pt-4">
                                        <x-filament::button
                                            type="button"
                                            wire:click="startBundleCheckout({{ $plan['id'] }})"
                                            :disabled="$plan['cta_disabled']"
                                            :color="$plan['cta_color']"
                                            class="w-full justify-center"
                                            icon="heroicon-m-arrow-right-circle"
                                        >
                                            {{ $plan['cta_label'] }}
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @elseif ($this->activeTab === 'addons')
                <!-- Tab 2: Individual add-on module cards grid without raw technical slugs -->
                <x-filament::section
                    heading="Modul Add-On Satuan"
                    description="Aktifkan atau perpanjang modul tambahan secara terpisah sesuai kebutuhan operasional tim Anda."
                    icon="heroicon-o-squares-plus"
                >
                    @if (count($this->billingOverview['addon_modules']) === 0)
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Belum ada modul add-on yang tersedia di katalog saat ini.
                        </p>
                    @else
                        <div class="grid grid-cols-1 items-stretch gap-6 md:grid-cols-3">
                            @foreach ($this->billingOverview['addon_modules'] as $addon)
                                <div
                                    wire:key="billing-addon-{{ $addon['module_id'] }}"
                                    class="flex h-full flex-col justify-between rounded-xl border border-gray-200 bg-gray-50/50 p-5 dark:border-white/10 dark:bg-white/5"
                                >
                                    <div class="space-y-3">
                                        <div class="flex items-start justify-between gap-2">
                                            <h4 class="text-base font-bold text-gray-950 dark:text-white">
                                                {{ $addon['name'] }}
                                            </h4>
                                            <x-filament::badge :color="$addon['status_color']" size="sm">
                                                {{ $addon['status_label'] }}
                                            </x-filament::badge>
                                        </div>

                                        <p class="text-xs leading-relaxed text-gray-600 dark:text-gray-400">
                                            {{ $addon['description'] }}
                                        </p>

                                        @if ($addon['prerequisite_text'])
                                            <p class="text-xs font-medium text-warning-700 dark:text-warning-400">
                                                {{ $addon['prerequisite_text'] }}
                                            </p>
                                        @endif

                                        <div class="space-y-1 border-t border-gray-200 pt-3 tabular-nums dark:border-white/10">
                                            <div class="flex items-baseline justify-between">
                                                <span class="text-xs text-gray-500 dark:text-gray-400">Tarif Bulanan</span>
                                                <span class="text-right">
                                                    @if (! empty($addon['has_active_monthly_promo']))
                                                        <span class="mr-1.5 text-xs text-gray-400 line-through dark:text-gray-500">
                                                            {{ $addon['monthly_normal_formatted'] }}
                                                        </span>
                                                    @endif
                                                    <span class="text-sm font-bold text-gray-950 dark:text-white">
                                                        {{ $addon['monthly_price_formatted'] }} / bln
                                                    </span>
                                                </span>
                                            </div>
                                            <div class="flex items-baseline justify-between">
                                                <span class="text-xs text-gray-500 dark:text-gray-400">Tarif Tahunan</span>
                                                <span class="text-right">
                                                    @if (! empty($addon['has_active_yearly_promo']))
                                                        <span class="mr-1.5 text-[11px] text-gray-400 line-through dark:text-gray-500">
                                                            {{ $addon['yearly_normal_formatted'] }}
                                                        </span>
                                                    @endif
                                                    <span class="text-xs font-semibold text-gray-700 dark:text-gray-300">
                                                        {{ $addon['yearly_price_formatted'] }} / thn
                                                    </span>
                                                </span>
                                            </div>
                                            @if ($addon['is_owned'])
                                                <div class="flex items-baseline justify-between pt-1">
                                                    <span class="text-xs text-gray-500 dark:text-gray-400">Masa Berlaku</span>
                                                    <span class="text-xs font-medium text-gray-800 dark:text-gray-200">
                                                        {{ $addon['expires_at_label'] }}
                                                    </span>
                                                </div>
                                            @endif
                                        </div>
                                    </div>

                                    <div class="mt-5 pt-2">
                                        <x-filament::button
                                            type="button"
                                            wire:click="startModuleCheckout({{ $addon['module_id'] }})"
                                            :color="$addon['cta_color']"
                                            class="w-full justify-center"
                                            icon="heroicon-m-credit-card"
                                        >
                                            {{ $addon['cta_label'] }}
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-filament::section>
            @else
                <!-- Tab 3: Tenant-isolated subscription billing history table -->
                <x-filament::section
                    heading="Riwayat Tagihan Langganan"
                    description="Daftar seluruh tagihan langganan paket dan modul perusahaan Anda beserta status pembayarannya."
                    icon="heroicon-o-receipt-percent"
                >
                    @if (count($this->billingOverview['invoices']) === 0)
                        <div class="flex flex-col items-center justify-center rounded-xl border border-dashed border-gray-300 px-6 py-10 text-center dark:border-white/15">
                            <x-filament::icon
                                icon="heroicon-o-document-text"
                                class="h-8 w-8 text-gray-400 dark:text-gray-500"
                            />
                            <p class="mt-3 text-sm font-semibold text-gray-900 dark:text-white">
                                Belum Ada Riwayat Tagihan
                            </p>
                            <p class="mt-1 max-w-md text-xs text-gray-500 dark:text-gray-400">
                                Tagihan langganan paket atau modul add-on yang Anda buat akan tercatat rapi di sini.
                            </p>
                        </div>
                    @else
                        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
                            <table class="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                                <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wider text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                    <tr>
                                        <th class="px-4 py-3">No. Tagihan</th>
                                        <th class="px-4 py-3">Paket / Modul</th>
                                        <th class="px-4 py-3">Siklus</th>
                                        <th class="px-4 py-3">Metode Pembayaran</th>
                                        <th class="px-4 py-3 text-right">Total</th>
                                        <th class="px-4 py-3">Tanggal Dibuat</th>
                                        <th class="px-4 py-3">Status</th>
                                        <th class="px-4 py-3 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                                    @foreach ($this->billingOverview['invoices'] as $invoice)
                                        <tr wire:key="billing-invoice-{{ $invoice['id'] }}">
                                            <td class="whitespace-nowrap px-4 py-3 font-mono text-xs font-semibold text-gray-950 dark:text-white">
                                                {{ $invoice['order_number'] }}
                                            </td>
                                            <td class="px-4 py-3 font-medium text-gray-900 dark:text-gray-100">
                                                {{ $invoice['item_label'] }}
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3 text-xs text-gray-600 dark:text-gray-400">
                                                {{ $invoice['cycle_label'] }}
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3 text-xs font-medium text-gray-700 dark:text-gray-300">
                                                {{ $invoice['payment_method_label'] }}
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-gray-950 dark:text-white">
                                                {{ $invoice['formatted_amount'] }}
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3 text-xs tabular-nums text-gray-600 dark:text-gray-400">
                                                {{ $invoice['created_at_label'] }}
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3">
                                                <x-filament::badge :color="$invoice['status_color']" size="sm">
                                                    {{ $invoice['status_label'] }}
                                                </x-filament::badge>
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                                @if ($invoice['is_pending'])
                                                    <div class="inline-flex items-center justify-end gap-2">
                                                        @if ($invoice['can_resume'])
                                                            <x-filament::button
                                                                type="button"
                                                                wire:click="showSubscriptionPayment({{ $invoice['id'] }})"
                                                                size="xs"
                                                                color="primary"
                                                                icon="heroicon-m-credit-card"
                                                            >
                                                                Lanjutkan Bayar
                                                            </x-filament::button>
                                                        @endif
                                                        <x-filament::button
                                                            type="button"
                                                            wire:click="syncHistorySubscription({{ $invoice['id'] }})"
                                                            size="xs"
                                                            color="gray"
                                                            outlined
                                                            icon="heroicon-m-arrow-path"
                                                        >
                                                            Cek Status
                                                        </x-filament::button>
                                                    </div>
                                                @elseif ($invoice['is_paid'])
                                                    <div class="inline-flex items-center gap-1.5 text-xs font-medium text-success-700 dark:text-success-400">
                                                        <x-filament::icon
                                                            icon="heroicon-m-check-badge"
                                                            class="h-4 w-4"
                                                        />
                                                        <span class="tabular-nums">Terverifikasi{{ $invoice['paid_at_label'] ? ' • ' . $invoice['paid_at_label'] : '' }}</span>
                                                    </div>
                                                @else
                                                    <span class="text-xs text-gray-400 dark:text-gray-500">-</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>
            @endif
        @else
            <!-- Mode B: Integrated 2-column checkout preview and state-locked Midtrans Platform payment screen -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <x-filament::button
                    type="button"
                    wire:click="backToCatalog"
                    color="gray"
                    outlined
                    size="sm"
                    icon="heroicon-m-arrow-left"
                >
                    Kembali ke Pilihan Paket
                </x-filament::button>

                <x-filament::badge color="info" size="sm">
                    @if ($this->checkoutStep === 'configure')
                        Langkah 1 dari 2 • Preview &amp; Pilih Metode Pembayaran
                    @else
                        Langkah 2 dari 2 • Pembayaran Tagihan Langganan
                    @endif
                </x-filament::badge>
            </div>

            @if ($this->checkoutStep === 'configure' && $this->checkoutPreview !== null)
                <!-- Mode B Step 1: Billing cycle selector, Direct-to-Channel Midtrans selector, and sticky billing preview -->
                <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
                    <!-- Left column: Step 1 configuration cards -->
                    <div class="space-y-6 lg:col-span-7">
                        <!-- Billing cycle radio card selector -->
                        <x-filament::section
                            heading="1. Pilih Siklus Pembayaran"
                            description="Pilih periode langganan bulanan atau tahunan. Rincian tagihan di samping langsung diperbarui otomatis."
                            icon="heroicon-o-calendar-days"
                        >
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <!-- Monthly cycle radio card -->
                                <button
                                    type="button"
                                    wire:click="setCheckoutBillingCycle('monthly')"
                                    class="flex flex-col justify-between rounded-xl border p-4 text-left transition {{ $this->checkoutBillingCycle === 'monthly' ? 'border-primary-600 bg-primary-50/70 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:ring-primary-400' : 'border-gray-200 bg-white hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:hover:border-white/20' }}"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-sm font-bold text-gray-950 dark:text-white">
                                            Bulanan
                                        </span>
                                        <span class="h-3.5 w-3.5 shrink-0 rounded-full {{ $this->checkoutBillingCycle === 'monthly' ? 'bg-primary-600 dark:bg-primary-400' : 'border border-gray-300 bg-white dark:border-white/20 dark:bg-transparent' }}"></span>
                                    </div>
                                    <p class="mt-2 text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                                        {{ $this->cycleComparisonPreviews['monthly']['total_formatted'] ?? '-' }}
                                    </p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        Berlaku 1 bulan penuh
                                    </p>
                                </button>

                                <!-- Yearly cycle radio card -->
                                <button
                                    type="button"
                                    wire:click="setCheckoutBillingCycle('yearly')"
                                    class="flex flex-col justify-between rounded-xl border p-4 text-left transition {{ $this->checkoutBillingCycle === 'yearly' ? 'border-primary-600 bg-primary-50/70 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:ring-primary-400' : 'border-gray-200 bg-white hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:hover:border-white/20' }}"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="text-sm font-bold text-gray-950 dark:text-white">
                                                Tahunan
                                            </span>
                                            @if (! empty($this->cycleComparisonPreviews['yearly']['savings_badge']))
                                                <x-filament::badge color="success" size="sm">
                                                    {{ $this->cycleComparisonPreviews['yearly']['savings_badge'] }}
                                                </x-filament::badge>
                                            @endif
                                        </div>
                                        <span class="h-3.5 w-3.5 shrink-0 rounded-full {{ $this->checkoutBillingCycle === 'yearly' ? 'bg-primary-600 dark:bg-primary-400' : 'border border-gray-300 bg-white dark:border-white/20 dark:bg-transparent' }}"></span>
                                    </div>
                                    <p class="mt-2 text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                                        {{ $this->cycleComparisonPreviews['yearly']['total_formatted'] ?? '-' }}
                                    </p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        Berlaku 12 bulan penuh
                                    </p>
                                </button>
                            </div>
                        </x-filament::section>

                        <!-- Direct-to-Channel Midtrans Platform payment method selector matching /pay & /pos UX -->
                        <x-filament::section
                            heading="2. Pilih Metode Pembayaran"
                            description="Pembayaran diproses aman melalui Midtrans Platform dan modul langsung aktif otomatis setelah lunas."
                            icon="heroicon-o-credit-card"
                        >
                            @if ($this->checkoutErrorMessage)
                                <div class="mb-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                                    {{ $this->checkoutErrorMessage }}
                                </div>
                            @endif

                            @if (count($this->paymentChannelGroups) === 0)
                                <div class="rounded-xl border border-warning-200 bg-warning-50 px-4 py-3 text-xs text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-300">
                                    Belum ada metode pembayaran Midtrans Platform yang diaktifkan di pengaturan Backoffice.
                                </div>
                            @else
                                <div class="space-y-5">
                                    @foreach ($this->paymentChannelGroups as $group)
                                        <div wire:key="payment-group-{{ $group['group_key'] }}" class="space-y-2.5">
                                            <div>
                                                <p class="text-xs font-bold uppercase tracking-wider text-gray-600 dark:text-gray-300">
                                                    {{ $group['group_label'] }}
                                                </p>
                                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                                    {{ $group['group_description'] }}
                                                </p>
                                            </div>

                                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                @foreach ($group['channels'] as $channel)
                                                    <button
                                                        type="button"
                                                        wire:key="payment-channel-{{ $channel['value'] }}"
                                                        wire:click="selectPaymentChannel('{{ $channel['value'] }}')"
                                                        class="flex items-start justify-between gap-3 rounded-xl border px-4 py-3.5 text-left transition {{ $this->selectedPaymentChannel === $channel['value'] ? 'border-primary-600 bg-primary-50/70 text-gray-950 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:text-white dark:ring-primary-400' : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-white/20' }}"
                                                    >
                                                        <div class="min-w-0 space-y-0.5">
                                                            <p class="text-sm font-semibold text-gray-950 dark:text-white">
                                                                {{ $channel['label'] }}
                                                            </p>
                                                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                                                {{ $channel['description'] }}
                                                            </p>
                                                        </div>
                                                        <span class="mt-1 h-3.5 w-3.5 shrink-0 rounded-full {{ $this->selectedPaymentChannel === $channel['value'] ? 'bg-primary-600 dark:bg-primary-400' : 'border border-gray-300 bg-white dark:border-white/20 dark:bg-transparent' }}"></span>
                                                    </button>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </x-filament::section>
                    </div>

                    <!-- Right column: Sticky checkout summary preview card -->
                    <div class="lg:col-span-5 lg:sticky lg:top-6">
                        <x-filament::section
                            heading="Preview Rincian Pembayaran"
                            icon="heroicon-o-receipt-percent"
                        >
                            <div class="space-y-4">
                                <!-- Selected item header & billing cycle badge -->
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <p class="text-base font-bold text-gray-950 dark:text-white">
                                            {{ $this->checkoutPreview['item_name'] }}
                                        </p>
                                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                            {{ $this->checkoutPreview['item_description'] }}
                                        </p>
                                    </div>
                                    <x-filament::badge color="primary" size="sm">
                                        {{ $this->checkoutPreview['billing_cycle_label'] }}
                                    </x-filament::badge>
                                </div>

                                <!-- Included modules checklist -->
                                <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-3.5 dark:border-white/10 dark:bg-white/5">
                                    <p class="text-xs font-semibold text-gray-700 dark:text-gray-300">
                                        Modul yang Diaktifkan / Diperpanjang
                                    </p>
                                    <ul class="mt-2 space-y-1.5 text-xs text-gray-700 dark:text-gray-300">
                                        @foreach ($this->checkoutPreview['included_module_names'] as $moduleName)
                                            <li class="flex items-start gap-2">
                                                <x-filament::icon
                                                    icon="heroicon-m-check-circle"
                                                    class="mt-0.5 h-3.5 w-3.5 shrink-0 text-success-600 dark:text-success-400"
                                                />
                                                <span>{{ $moduleName }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>

                                <!-- Estimated new active validity period -->
                                <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-white px-3.5 py-2.5 text-xs dark:border-white/10 dark:bg-gray-900">
                                    <span class="text-gray-500 dark:text-gray-400">Estimasi Masa Aktif</span>
                                    <span class="font-semibold tabular-nums text-gray-950 dark:text-white">
                                        {{ $this->checkoutPreview['effective_period_text'] }}
                                    </span>
                                </div>

                                <!-- Promo code input and apply/remove controls -->
                                <div class="space-y-2 border-t border-gray-200 pt-4 dark:border-white/10">
                                    <label for="checkout-promo-code" class="block text-xs font-semibold text-gray-700 dark:text-gray-300">
                                        Kode Promo (Opsional)
                                    </label>
                                    <div class="flex items-center gap-2">
                                        <x-filament::input.wrapper class="flex-1">
                                            <x-filament::input
                                                id="checkout-promo-code"
                                                type="text"
                                                wire:model="promoCodeInput"
                                                placeholder="Contoh: HEMAT20"
                                                class="uppercase"
                                                :disabled="$this->appliedPromoCode !== null"
                                            />
                                        </x-filament::input.wrapper>

                                        @if ($this->appliedPromoCode !== null)
                                            <x-filament::button
                                                type="button"
                                                wire:click="removePromoCode"
                                                color="danger"
                                                outlined
                                                size="sm"
                                                icon="heroicon-m-x-mark"
                                            >
                                                Hapus
                                            </x-filament::button>
                                        @else
                                            <x-filament::button
                                                type="button"
                                                wire:click="applyPromoCode"
                                                color="gray"
                                                size="sm"
                                                icon="heroicon-m-ticket"
                                            >
                                                Terapkan
                                            </x-filament::button>
                                        @endif
                                    </div>

                                    @if ($this->promoFeedbackError)
                                        <p class="text-xs font-medium text-danger-600 dark:text-danger-400">
                                            {{ $this->promoFeedbackError }}
                                        </p>
                                    @endif

                                    @if ($this->promoFeedbackSuccess)
                                        <p class="text-xs font-medium text-success-600 dark:text-success-400">
                                            {{ $this->promoFeedbackSuccess }}
                                        </p>
                                    @endif
                                </div>

                                <!-- Price breakdown with strict tabular-nums alignment -->
                                <div class="space-y-2.5 border-t border-gray-200 pt-4 text-sm tabular-nums dark:border-white/10">
                                    <div class="flex items-center justify-between text-gray-600 dark:text-gray-400">
                                        <span>Subtotal ({{ $this->checkoutPreview['billing_cycle_label'] }})</span>
                                        <span>{{ $this->checkoutPreview['subtotal_formatted'] }}</span>
                                    </div>

                                    @if ($this->checkoutPreview['has_discount'])
                                        <div class="flex items-center justify-between font-medium text-success-600 dark:text-success-400">
                                            <span>{{ $this->checkoutPreview['discount_label'] ?? ('Diskon Tahunan ('.$this->checkoutPreview['savings_percent'].'%)') }}</span>
                                            <span>-{{ $this->checkoutPreview['discount_formatted'] }}</span>
                                        </div>
                                    @endif

                                    @if (! empty($this->checkoutPreview['promo_code_applied']))
                                        <div class="flex items-center justify-between font-medium text-success-600 dark:text-success-400">
                                            <span>{{ $this->checkoutPreview['promo_code_summary_label'] }}</span>
                                            <span>-{{ $this->checkoutPreview['promo_code_discount_formatted'] }}</span>
                                        </div>
                                    @endif

                                    <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-gray-50/70 px-3.5 py-3 text-base font-bold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                        <span>Total Pembayaran</span>
                                        <span>{{ $this->checkoutPreview['total_formatted'] }}</span>
                                    </div>
                                </div>

                                @if (! $this->isPlatformMidtransReady)
                                    <!-- Friendly notice listing exact readiness diagnostics from PlatformPaymentConfigService -->
                                    <div class="space-y-1.5 rounded-xl border border-warning-200 bg-warning-50 px-4 py-3 text-xs text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-300">
                                        <p class="font-semibold">
                                            Pembayaran otomatis Midtrans Platform belum siap digunakan.
                                        </p>
                                        <ul class="list-disc space-y-0.5 pl-4">
                                            @foreach ($this->platformReadiness['issues'] as $issue)
                                                <li>{{ $issue }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                <x-filament::button
                                    type="button"
                                    wire:click="submitCheckout"
                                    wire:loading.attr="disabled"
                                    wire:target="submitCheckout"
                                    :disabled="! $this->canSubmitCheckout"
                                    color="primary"
                                    icon="heroicon-m-lock-closed"
                                    class="w-full justify-center"
                                >
                                    <span wire:loading.remove wire:target="submitCheckout">
                                        Buat Tagihan &amp; Bayar Sekarang
                                    </span>
                                    <span wire:loading wire:target="submitCheckout">
                                        Membuat Tagihan Midtrans...
                                    </span>
                                </x-filament::button>
                            </div>
                        </x-filament::section>
                    </div>
                </div>
            @elseif ($this->latestCheckout !== null)
                <!-- Mode B Step 2: State-locked active payment invoice, settled confirmation, or expired/cancelled state -->
                @if ($this->latestCheckout['status_value'] === 'paid')
                    <!-- Verified paid subscription confirmation card -->
                    <x-filament::section
                        heading="Pembayaran Berhasil Diverifikasi"
                        description="Terima kasih! Pembayaran tagihan langganan telah lunas dan paket/modul Anda langsung aktif."
                        icon="heroicon-o-check-circle"
                    >
                        <x-slot name="headerEnd">
                            <x-filament::badge color="success">
                                Lunas
                            </x-filament::badge>
                        </x-slot>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Nomor Tagihan</p>
                                <p class="mt-1 font-mono text-sm font-bold text-gray-950 dark:text-white">
                                    {{ $this->latestCheckout['order_number'] }}
                                </p>
                            </div>

                            <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Paket / Modul</p>
                                <p class="mt-1 text-sm font-bold text-gray-950 dark:text-white">
                                    {{ $this->latestCheckout['item_name'] }} ({{ $this->latestCheckout['cycle_label'] }})
                                </p>
                            </div>

                            <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Total Dibayar</p>
                                <p class="mt-1 text-lg font-bold tabular-nums text-success-700 dark:text-success-400">
                                    {{ $this->latestCheckout['formatted_amount'] }}
                                </p>
                            </div>
                        </div>

                        <div class="mt-6 flex justify-end border-t border-gray-200 pt-4 dark:border-white/10">
                            <x-filament::button
                                type="button"
                                wire:click="backToCatalog"
                                color="primary"
                                icon="heroicon-m-check"
                            >
                                Selesai &amp; Kembali ke Paket Aktif
                            </x-filament::button>
                        </div>
                    </x-filament::section>
                @elseif ($this->latestCheckout['status_value'] === 'pending')
                    <!-- State Lock: Active pending Midtrans Platform invoice with Alpine countdown and 3 explicit action buttons -->
                    <div
                        wire:key="subscription-payment-lock-{{ $this->latestCheckout['subscription_id'] }}"
                        x-data="{
                            expiresAtIso: @js($this->latestCheckout['expires_at_iso'] ?? null),
                            isServerExpired: @js($this->latestCheckout['is_expired'] ?? false),
                            remainingSeconds: null,
                            timerId: null,
                            init() {
                                this.tick();
                                if (this.expiresAtIso) {
                                    this.timerId = setInterval(() => this.tick(), 1000);
                                }
                            },
                            destroy() {
                                if (this.timerId) {
                                    clearInterval(this.timerId);
                                    this.timerId = null;
                                }
                            },
                            tick() {
                                if (! this.expiresAtIso) {
                                    this.remainingSeconds = null;
                                    return;
                                }
                                const targetMs = Date.parse(this.expiresAtIso);
                                if (Number.isNaN(targetMs)) {
                                    this.remainingSeconds = null;
                                    return;
                                }
                                this.remainingSeconds = Math.max(0, Math.floor((targetMs - Date.now()) / 1000));
                            },
                            get isCountdownExpired() {
                                return this.isServerExpired || (this.remainingSeconds !== null && this.remainingSeconds <= 0);
                            },
                            get formattedCountdown() {
                                if (this.isCountdownExpired) {
                                    return '00:00';
                                }
                                if (this.remainingSeconds === null) {
                                    return '--:--';
                                }
                                const hours = Math.floor(this.remainingSeconds / 3600);
                                const mins = Math.floor((this.remainingSeconds % 3600) / 60);
                                const secs = this.remainingSeconds % 60;
                                const mm = String(mins).padStart(2, '0');
                                const ss = String(secs).padStart(2, '0');
                                return hours > 0 ? String(hours).padStart(2, '0') + ':' + mm + ':' + ss : mm + ':' + ss;
                            },
                            get countdownTextClass() {
                                if (this.isCountdownExpired) {
                                    return 'text-danger-600 dark:text-danger-400';
                                }
                                if (this.remainingSeconds !== null && this.remainingSeconds < 180) {
                                    return 'text-warning-600 dark:text-warning-400';
                                }
                                return 'text-gray-950 dark:text-white';
                            }
                        }"
                        class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12"
                    >
                        <!-- Left column: Active locked payment instructions and countdown -->
                        <div class="lg:col-span-7">
                            <x-filament::section
                                heading="Selesaikan Pembayaran Langganan"
                                :description="'No. Tagihan ' . $this->latestCheckout['order_number'] . ' • Bayar via Snap Pop-up atau buka halaman pembayaran Midtrans.'"
                                icon="heroicon-o-credit-card"
                            >
                                <x-slot name="headerEnd">
                                    <x-filament::badge color="warning">
                                        Menunggu Pembayaran
                                    </x-filament::badge>
                                </x-slot>

                                <!-- 3-card status summary grid matching /pay and /pos -->
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                            Total Tagihan
                                        </p>
                                        <p class="mt-1.5 text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                                            {{ $this->latestCheckout['formatted_amount'] }}
                                        </p>
                                    </div>

                                    <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                            Metode Terpilih
                                        </p>
                                        <p class="mt-1.5 text-sm font-bold text-gray-950 dark:text-white">
                                            {{ $this->latestCheckout['payment_channel_label'] }}
                                        </p>
                                        <p class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                            Terkunci selama tagihan aktif
                                        </p>
                                    </div>

                                    <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                            Sisa Waktu Pembayaran
                                        </p>
                                        <p
                                            class="mt-1.5 text-lg font-bold tabular-nums"
                                            :class="countdownTextClass"
                                            x-text="formattedCountdown"
                                        >
                                            --:--
                                        </p>
                                        <p class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                            <span x-show="! isCountdownExpired">Berlaku hingga {{ $this->latestCheckout['expires_at_label'] }}</span>
                                            <span x-show="isCountdownExpired" x-cloak class="font-semibold text-danger-600 dark:text-danger-400">Waktu Habis</span>
                                        </p>
                                    </div>
                                </div>

                                <!-- Inline error banners -->
                                @if ($this->checkoutErrorMessage)
                                    <div class="mt-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                                        {{ $this->checkoutErrorMessage }}
                                    </div>
                                @endif

                                <div
                                    x-show="snapError"
                                    x-cloak
                                    class="mt-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300"
                                >
                                    <span x-text="snapError"></span>
                                </div>

                                @if ($this->latestCheckout['payment_mode'] === 'core_api' && $this->latestCheckout['payment_channel'] === 'qris')
                                    <!-- Core API QRIS instructions when Core API checkout mode is used -->
                                    <div class="mt-4 space-y-3 rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                        @if ($this->latestCheckout['qris_url'] !== '')
                                            <img
                                                src="{{ $this->latestCheckout['qris_url'] }}"
                                                alt="QRIS Pembayaran {{ $this->latestCheckout['order_number'] }}"
                                                class="mx-auto h-44 w-44 rounded-lg border border-gray-200 bg-white object-contain p-2 dark:border-white/10"
                                            />
                                        @endif
                                        @if ($this->latestCheckout['qris_string'] !== '')
                                            <p class="break-all font-mono text-xs text-gray-700 dark:text-gray-300">
                                                {{ $this->latestCheckout['qris_string'] }}
                                            </p>
                                        @endif
                                    </div>
                                @elseif ($this->latestCheckout['payment_mode'] === 'core_api' && $this->latestCheckout['va_number'] !== '')
                                    <!-- Core API Virtual Account copy panel when Core API VA mode is used -->
                                    <div x-data="{ copied: false }" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                        <div>
                                            <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                                {{ $this->latestCheckout['va_bank'] }} Virtual Account
                                            </p>
                                            <p class="mt-1 font-mono text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                                {{ $this->latestCheckout['va_number'] }}
                                            </p>
                                        </div>
                                        <x-filament::button
                                            type="button"
                                            size="xs"
                                            color="gray"
                                            outlined
                                            icon="heroicon-m-clipboard-document"
                                            data-copy-value="{{ $this->latestCheckout['va_number'] }}"
                                            x-on:click.prevent="navigator.clipboard?.writeText($el.dataset.copyValue || ''); copied = true; setTimeout(() => copied = false, 2000)"
                                        >
                                            <span x-show="! copied">Salin No. VA</span>
                                            <span x-show="copied" x-cloak>Tersalin</span>
                                        </x-filament::button>
                                    </div>
                                @endif

                                <!-- Primary and secondary action buttons for locked payment state -->
                                <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($this->latestCheckout['snap_token'] !== '')
                                            <x-filament::button
                                                type="button"
                                                color="primary"
                                                icon="heroicon-m-credit-card"
                                                data-snap-token="{{ $this->latestCheckout['snap_token'] }}"
                                                data-client-key="{{ $this->latestCheckout['snap_client_key'] }}"
                                                data-snap-js-url="{{ $this->latestCheckout['snap_js_url'] }}"
                                                data-payment-url="{{ $this->latestCheckout['payment_url'] }}"
                                                x-on:click.prevent="reopenFromButton($el)"
                                                x-bind:disabled="isCountdownExpired || loadingSnap"
                                            >
                                                <span x-show="! loadingSnap">Buka Layar Pembayaran Midtrans</span>
                                                <span x-show="loadingSnap" x-cloak>Memuat Midtrans...</span>
                                            </x-filament::button>
                                        @endif

                                        @if ($this->latestCheckout['payment_url'] !== '')
                                            <x-filament::button
                                                tag="a"
                                                :href="$this->latestCheckout['payment_url']"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                color="gray"
                                                outlined
                                                icon="heroicon-m-arrow-top-right-on-square"
                                            >
                                                Buka Halaman Pembayaran
                                            </x-filament::button>
                                        @endif

                                        <x-filament::button
                                            type="button"
                                            wire:click="refreshLatestCheckoutStatus"
                                            color="gray"
                                            icon="heroicon-m-arrow-path"
                                        >
                                            Cek Status Pembayaran
                                        </x-filament::button>
                                    </div>

                                    <x-filament::button
                                        type="button"
                                        wire:click="cancelActiveCheckout"
                                        wire:confirm="Batalkan tagihan ini dan pilih metode pembayaran lain?"
                                        color="danger"
                                        outlined
                                        icon="heroicon-m-x-circle"
                                    >
                                        Batalkan &amp; Ganti Metode
                                    </x-filament::button>
                                </div>
                            </x-filament::section>
                        </div>

                        <!-- Right column: Locked invoice summary card -->
                        <div class="lg:col-span-5 lg:sticky lg:top-6">
                            <x-filament::section
                                heading="Ringkasan Tagihan Terkunci"
                                icon="heroicon-o-lock-closed"
                            >
                                <div class="space-y-3 text-sm">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-gray-500 dark:text-gray-400">No. Tagihan</span>
                                        <span class="font-mono text-xs font-bold text-gray-950 dark:text-white">
                                            {{ $this->latestCheckout['order_number'] }}
                                        </span>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-gray-500 dark:text-gray-400">Paket / Modul</span>
                                        <span class="font-semibold text-gray-950 dark:text-white">
                                            {{ $this->latestCheckout['item_name'] }}
                                        </span>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-gray-500 dark:text-gray-400">Siklus Langganan</span>
                                        <span class="font-medium text-gray-800 dark:text-gray-200">
                                            {{ $this->latestCheckout['cycle_label'] }}
                                        </span>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-gray-500 dark:text-gray-400">Metode Pembayaran</span>
                                        <span class="font-medium text-gray-800 dark:text-gray-200">
                                            {{ $this->latestCheckout['payment_channel_label'] }}
                                        </span>
                                    </div>
                                    <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-gray-50/70 px-3.5 py-3 text-base font-bold tabular-nums text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                                        <span>Total Pembayaran</span>
                                        <span>{{ $this->latestCheckout['formatted_amount'] }}</span>
                                    </div>
                                    <p class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">
                                        Pilihan siklus dan metode pembayaran dikunci sementara agar tidak terjadi transaksi ganda. Klik <strong>Batalkan &amp; Ganti Metode</strong> jika ingin mengganti kanal pembayaran.
                                    </p>
                                </div>
                            </x-filament::section>
                        </div>
                    </div>
                @else
                    <!-- Expired, cancelled, or failed subscription invoice notice -->
                    <x-filament::section
                        heading="Tagihan Tidak Lagi Aktif"
                        :description="'Tagihan ' . $this->latestCheckout['order_number'] . ' berstatus ' . $this->latestCheckout['status_label'] . '.'"
                        icon="heroicon-o-exclamation-triangle"
                    >
                        <x-slot name="headerEnd">
                            <x-filament::badge :color="$this->latestCheckout['status_color']">
                                {{ $this->latestCheckout['status_label'] }}
                            </x-filament::badge>
                        </x-slot>

                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Anda dapat membuat tagihan baru dan memilih metode pembayaran lain kapan saja.
                        </p>

                        <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
                            <x-filament::button
                                type="button"
                                wire:click="retryCheckoutWithNewMethod"
                                color="primary"
                                icon="heroicon-m-arrow-path"
                            >
                                Pilih Metode Pembayaran Baru
                            </x-filament::button>
                            <x-filament::button
                                type="button"
                                wire:click="backToCatalog"
                                color="gray"
                                outlined
                            >
                                Kembali ke Pilihan Paket
                            </x-filament::button>
                        </div>
                    </x-filament::section>
                @endif
            @endif
        @endif
    </div>
</x-filament-panels::page>
