<!-- Interactive two-column POS Cashier page built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    @include('platform::components.midtrans-snap-assets')

    <!-- Compact POS workspace header bar with tenant identity, shift status, fullscreen toggle, and admin return action -->
    <div
        x-data="{
            isFullscreen: Boolean(document.fullscreenElement),
            syncFullscreen() {
                this.isFullscreen = Boolean(document.fullscreenElement);
            },
            async toggleFullscreen() {
                if (! document.fullscreenElement) {
                    if (document.documentElement.requestFullscreen) {
                        await document.documentElement.requestFullscreen();
                    }
                } else if (document.exitFullscreen) {
                    await document.exitFullscreen();
                }
                this.syncFullscreen();
            }
        }"
        x-on:fullscreenchange.document="syncFullscreen()"
        class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-white/10 dark:bg-gray-900"
    >
        <!-- Left header info: company identity, cashier name, and active shift badge -->
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-2">
                <span class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ $this->workspaceHeader['company_name'] }}
                </span>
                <span class="rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300">
                    Kasir POS
                </span>
            </div>

            <span class="hidden h-5 w-px bg-gray-200 sm:block dark:bg-white/10" aria-hidden="true"></span>

            @if ($this->workspaceHeader['has_active_shift'])
                <x-filament::badge color="success" icon="heroicon-m-check-circle">
                    Shift Aktif
                </x-filament::badge>
                <span class="text-xs font-medium text-gray-600 dark:text-gray-300">
                    Cabang: {{ $this->workspaceHeader['branch_name'] }}
                </span>
            @else
                <x-filament::badge color="warning" icon="heroicon-m-exclamation-triangle">
                    Shift Belum Dibuka
                </x-filament::badge>
            @endif

            <span class="hidden text-xs text-gray-500 md:inline dark:text-gray-400">
                Kasir: {{ $this->workspaceHeader['cashier_name'] }}
            </span>
        </div>

        <!-- Right header actions: fullscreen mode toggle, shift management, and back to admin panel -->
        <div class="flex flex-wrap items-center gap-2">
            <!-- Enter fullscreen button -->
            <x-filament::button
                type="button"
                color="gray"
                size="sm"
                icon="heroicon-m-arrows-pointing-out"
                x-show="! isFullscreen"
                x-on:click="toggleFullscreen()"
            >
                Layar Penuh
            </x-filament::button>

            <!-- Exit fullscreen button -->
            <x-filament::button
                type="button"
                color="gray"
                size="sm"
                icon="heroicon-m-arrows-pointing-in"
                x-show="isFullscreen"
                x-cloak
                x-on:click="toggleFullscreen()"
            >
                Keluar Layar Penuh
            </x-filament::button>

            <x-filament::button
                tag="a"
                :href="$this->workspaceHeader['shift_management_url']"
                color="gray"
                size="sm"
                icon="heroicon-m-clock"
            >
                Kelola Shift
            </x-filament::button>

            <x-filament::button
                tag="a"
                :href="$this->workspaceHeader['admin_dashboard_url']"
                color="gray"
                size="sm"
                icon="heroicon-m-arrow-left"
            >
                Kembali ke Panel Admin
            </x-filament::button>
        </div>
    </div>

    @if (! $this->activeShift)
        <!-- Guided empty state when no cashier shift is currently open -->
        <x-filament::section
            heading="Shift Kasir Belum Dibuka"
            description="Anda harus membuka shift kasir pada cabang aktif sebelum dapat memproses transaksi penjualan POS."
            icon="heroicon-o-clock"
        >
            <div class="flex flex-wrap items-center justify-between gap-4 p-1">
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Buka shift kasir untuk mencatat modal awal kas laci dan melacak total transaksi tunai harian secara akurat.
                </p>

                <x-filament::button
                    tag="a"
                    :href="$this->shiftsPageUrl"
                    icon="heroicon-m-play"
                    color="primary"
                >
                    Buka Shift Kasir
                </x-filament::button>
            </div>
        </x-filament::section>
    @else
        <!-- Active cashier workspace wired to the global window.erpMidtransSnap modal helper -->
        <div
            x-data="{
                loadingSnap: false,
                snapError: null,
                async launchSnap(payload) {
                    const helper = window.erpMidtransSnap;
                    if (! helper || typeof helper.open !== 'function') {
                        this.snapError = 'Helper Midtrans Snap belum siap. Muat ulang halaman atau gunakan Buka Link Pembayaran.';
                        return;
                    }
                    await helper.open({
                        snapToken: payload?.snapToken || '',
                        clientKey: payload?.clientKey || '',
                        snapJsUrl: payload?.snapJsUrl || '',
                        paymentUrl: payload?.paymentUrl || '',
                        onSuccess: () => { $wire.checkQrisPaymentStatus(); },
                        onPending: () => { $wire.checkQrisPaymentStatus(); },
                        onError: () => { $wire.checkQrisPaymentStatus(); },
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
        >

        @if ($this->lastCompletedOrder !== null)
            <!-- Completed POS transaction receipt banner with direct 80mm and 58mm thermal print buttons -->
            <div class="mb-5">
                <x-filament::section>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-3">
                            <x-filament::badge color="success" icon="heroicon-m-check-circle">
                                Transaksi Berhasil
                            </x-filament::badge>
                            <span class="font-mono text-sm font-semibold text-gray-950 dark:text-white">
                                {{ $this->lastCompletedOrder['order_number'] }}
                            </span>
                            <span class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">
                                {{ $this->lastCompletedOrder['formatted_total'] }}
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button
                                tag="a"
                                :href="$this->lastCompletedOrder['receipt_url_80']"
                                target="_blank"
                                rel="noopener noreferrer"
                                color="primary"
                                size="sm"
                                icon="heroicon-m-printer"
                            >
                                Cetak Struk (80mm)
                            </x-filament::button>
                            <x-filament::button
                                tag="a"
                                :href="$this->lastCompletedOrder['receipt_url_58']"
                                target="_blank"
                                rel="noopener noreferrer"
                                color="gray"
                                size="sm"
                                icon="heroicon-m-printer"
                            >
                                Struk 58mm
                            </x-filament::button>
                            <x-filament::button
                                type="button"
                                wire:click="dismissLastCompletedOrder"
                                color="gray"
                                size="sm"
                                icon="heroicon-m-x-mark"
                            >
                                Tutup
                            </x-filament::button>
                        </div>
                    </div>
                </x-filament::section>
            </div>
        @endif

        <!-- Pending Midtrans online payment status panel (auto-hidden once paid) with live countdown and single-row actions -->
        @if ($this->pendingQrisPayment !== null && ! ($this->pendingQrisPayment['is_paid'] ?? false))
            <div
                wire:key="pending-midtrans-{{ $this->pendingQrisPayment['payment_id'] }}-{{ $this->pendingQrisPayment['is_paid'] ? 'paid' : 'open' }}"
                x-data="{
                    expiresAtIso: @js($this->pendingQrisPayment['expires_at_iso']),
                    isPaid: @js($this->pendingQrisPayment['is_paid']),
                    isServerExpired: @js($this->pendingQrisPayment['is_expired']),
                    remainingSeconds: null,
                    expiredSynced: false,
                    timerId: null,
                    init() {
                        this.tick();
                        if (! this.isPaid && this.expiresAtIso) {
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
                        if (this.isPaid) {
                            this.remainingSeconds = null;
                            return;
                        }
                        if (! this.expiresAtIso) {
                            this.remainingSeconds = null;
                            return;
                        }
                        const targetMs = Date.parse(this.expiresAtIso);
                        if (Number.isNaN(targetMs)) {
                            this.remainingSeconds = null;
                            return;
                        }
                        const diffSec = Math.max(0, Math.floor((targetMs - Date.now()) / 1000));
                        this.remainingSeconds = diffSec;
                        if (diffSec === 0 && ! this.expiredSynced && ! this.isServerExpired) {
                            this.expiredSynced = true;
                            if (this.timerId) {
                                clearInterval(this.timerId);
                                this.timerId = null;
                            }
                            $wire.checkQrisPaymentStatus();
                        }
                    },
                    get isCountdownExpired() {
                        return this.isServerExpired || (this.remainingSeconds !== null && this.remainingSeconds <= 0);
                    },
                    get formattedCountdown() {
                        if (this.isPaid) {
                            return 'Lunas';
                        }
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
                        if (this.isPaid) {
                            return 'text-success-600 dark:text-success-400';
                        }
                        if (this.isCountdownExpired) {
                            return 'text-danger-600 dark:text-danger-400';
                        }
                        if (this.remainingSeconds !== null && this.remainingSeconds < 180) {
                            return 'text-warning-600 dark:text-warning-400';
                        }
                        return 'text-gray-950 dark:text-white';
                    }
                }"
                class="mb-6"
            >
                <x-filament::section
                    :heading="$this->pendingQrisPayment['heading']"
                    :description="'Order ' . $this->pendingQrisPayment['order_number'] . ' • ' . $this->pendingQrisPayment['channel_label'] . ' • Ref: ' . $this->pendingQrisPayment['gateway_reference']"
                    icon="heroicon-o-credit-card"
                >
                    <x-slot name="headerEnd">
                        <x-filament::badge :color="$this->pendingQrisPayment['status_color']">
                            {{ $this->pendingQrisPayment['status_label'] }}
                        </x-filament::badge>
                    </x-slot>

                    <!-- Clean 3-column summary cards for bill amount, channel status, and live expiry timer -->
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                        <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                            <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                Total Tagihan
                            </p>
                            <p class="mt-1.5 text-xl font-bold tabular-nums text-gray-950 dark:text-white">
                                {{ $this->pendingQrisPayment['formatted_amount'] }}
                            </p>
                        </div>

                        <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                            <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                Metode &amp; Status
                            </p>
                            <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $this->pendingQrisPayment['channel_label'] }}
                                </span>
                                <x-filament::badge :color="$this->pendingQrisPayment['status_color']" size="sm">
                                    {{ $this->pendingQrisPayment['status_label'] }}
                                </x-filament::badge>
                            </div>
                        </div>

                        <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                            <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                Sisa Waktu Pembayaran
                            </p>
                            <p
                                class="mt-1.5 text-xl font-bold tabular-nums"
                                :class="countdownTextClass"
                                x-text="formattedCountdown"
                            >
                                {{ ($this->pendingQrisPayment['is_expired'] ?? false) ? '00:00' : '--:--' }}
                            </p>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                @if ($this->pendingQrisPayment['is_paid'])
                                    Pembayaran Diterima
                                @else
                                    <span x-show="! isCountdownExpired">Berlaku hingga {{ $this->pendingQrisPayment['expires_at_formatted'] }}</span>
                                    <span x-show="isCountdownExpired" x-cloak class="font-medium text-danger-600 dark:text-danger-400">Waktu Habis</span>
                                @endif
                            </p>
                        </div>
                    </div>

                    <!-- Inline Snap script load warning when browser blocks pop-up or key is missing -->
                    <div
                        x-show="snapError"
                        x-cloak
                        class="mt-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300"
                    >
                        <span x-text="snapError"></span>
                    </div>

                    @if ($this->pendingQrisPayment['payment_mode'] !== 'snap')
                        @if ($this->pendingQrisPayment['va_number'] !== '')
                            <!-- Core API Virtual Account bank and copyable VA number -->
                            <div x-data="{ copied: false }" class="mt-4 rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                    {{ $this->pendingQrisPayment['va_bank'] }} Virtual Account
                                </p>
                                <div class="mt-1.5 flex flex-wrap items-center justify-between gap-2">
                                    <p class="font-mono text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                        {{ $this->pendingQrisPayment['va_number'] }}
                                    </p>
                                    <x-filament::button
                                        type="button"
                                        size="xs"
                                        color="gray"
                                        icon="heroicon-m-clipboard-document"
                                        data-copy-value="{{ $this->pendingQrisPayment['va_number'] }}"
                                        x-on:click.prevent="navigator.clipboard?.writeText($el.dataset.copyValue || ''); copied = true; setTimeout(() => copied = false, 2000)"
                                    >
                                        <span x-show="! copied">Salin No. VA</span>
                                        <span x-show="copied" x-cloak>Tersalin</span>
                                    </x-filament::button>
                                </div>
                            </div>
                        @else
                            <!-- Core API QRIS payload string and image preview -->
                            <div class="mt-4 space-y-3">
                                @if ($this->pendingQrisPayment['qris_url'] !== '')
                                    <div class="flex justify-center rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                                        <img
                                            src="{{ $this->pendingQrisPayment['qris_url'] }}"
                                            alt="QRIS {{ $this->pendingQrisPayment['order_number'] }}"
                                            class="h-40 w-40 rounded-lg object-contain"
                                        />
                                    </div>
                                @endif

                                <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                        Kode / Tautan QRIS
                                    </p>
                                    <p class="mt-1.5 break-all font-mono text-xs text-gray-700 dark:text-gray-300">
                                        {{ $this->pendingQrisPayment['qris_string'] }}
                                    </p>
                                </div>
                            </div>
                        @endif
                    @endif

                    <!-- Single organized action bar: 1 primary CTA + secondary utilities on left, cancel & close on right -->
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($this->pendingQrisPayment['payment_mode'] === 'snap' && $this->pendingQrisPayment['snap_token'] !== '')
                                <x-filament::button
                                    type="button"
                                    data-snap-token="{{ $this->pendingQrisPayment['snap_token'] }}"
                                    data-client-key="{{ $this->pendingQrisPayment['snap_client_key'] }}"
                                    data-snap-js-url="{{ $this->pendingQrisPayment['snap_js_url'] }}"
                                    data-payment-url="{{ $this->pendingQrisPayment['payment_url'] ?? '' }}"
                                    x-on:click.prevent="reopenFromButton($el)"
                                    x-bind:disabled="isPaid || isCountdownExpired || loadingSnap"
                                    :disabled="$this->pendingQrisPayment['is_paid'] || ($this->pendingQrisPayment['is_expired'] ?? false)"
                                    color="primary"
                                    size="sm"
                                    icon="heroicon-m-credit-card"
                                >
                                    <span x-show="! loadingSnap">Buka Ulang Modal Snap</span>
                                    <span x-show="loadingSnap" x-cloak>Memuat Midtrans...</span>
                                </x-filament::button>
                            @endif

                            @if ($this->pendingQrisPayment['payment_url'])
                                <x-filament::button
                                    tag="a"
                                    :href="$this->pendingQrisPayment['payment_url']"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    outlined
                                    color="gray"
                                    size="sm"
                                    icon="heroicon-m-arrow-top-right-on-square"
                                >
                                    Buka Link Pembayaran
                                </x-filament::button>
                            @endif

                            <x-filament::button
                                type="button"
                                wire:click="checkQrisPaymentStatus"
                                outlined
                                color="gray"
                                size="sm"
                                icon="heroicon-m-arrow-path"
                            >
                                Cek Status
                            </x-filament::button>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @if (! $this->pendingQrisPayment['is_paid'])
                                <x-filament::button
                                    type="button"
                                    wire:click="cancelPendingOnlinePayment"
                                    wire:confirm="Yakin ingin membatalkan transaksi ini?"
                                    outlined
                                    color="danger"
                                    size="sm"
                                    icon="heroicon-m-x-circle"
                                >
                                    Batalkan Transaksi
                                </x-filament::button>
                            @endif

                            <x-filament::button
                                type="button"
                                wire:click="dismissQrisPanel"
                                outlined
                                color="gray"
                                size="sm"
                            >
                                Tutup
                            </x-filament::button>
                        </div>
                    </div>
                </x-filament::section>
            </div>
        @endif

        <!-- Responsive 2-column POS workspace: 8-col catalog on the left, 4-col sticky cart and checkout on the right -->
        <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
            <!-- Left column: searchable and category-filterable product variant catalog -->
            <div class="lg:col-span-8">
                <x-filament::section
                    heading="Katalog Produk & Varian"
                    description="Cari nama produk, varian, SKU, atau barcode lalu tambahkan ke keranjang."
                >
                    <div class="space-y-4">
                        <!-- Full-width product search bar -->
                        <div class="w-full">
                            <x-filament::input.wrapper class="w-full" prefix-icon="heroicon-m-magnifying-glass">
                                <x-filament::input
                                    type="text"
                                    wire:model.live.debounce.300ms="search"
                                    placeholder="Cari produk, SKU, atau barcode..."
                                />
                            </x-filament::input.wrapper>
                        </div>

                        <!-- Category filter pill buttons -->
                        @if (count($this->categories) > 0)
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::button
                                    type="button"
                                    wire:click="selectCategory(null)"
                                    size="xs"
                                    :color="$this->selectedCategoryId === null ? 'primary' : 'gray'"
                                    :outlined="$this->selectedCategoryId !== null"
                                >
                                    Semua
                                </x-filament::button>

                                @foreach ($this->categories as $category)
                                    <x-filament::button
                                        type="button"
                                        wire:click="selectCategory({{ $category['id'] }})"
                                        size="xs"
                                        :color="$this->selectedCategoryId === $category['id'] ? 'primary' : 'gray'"
                                        :outlined="$this->selectedCategoryId !== $category['id']"
                                    >
                                        {{ $category['name'] }}
                                    </x-filament::button>
                                @endforeach
                            </div>
                        @endif

                        @if (count($this->catalogItems) === 0)
                            <!-- Empty catalog search state -->
                            <div class="rounded-xl border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-white/15 dark:text-gray-400">
                                Tidak ada varian produk aktif yang cocok dengan pencarian atau kategori yang dipilih.
                            </div>
                        @else
                            <!-- Spacious 3-column laptop / 4-column ultrawide catalog grid -->
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-3 2xl:grid-cols-4">
                                @foreach ($this->catalogItems as $item)
                                    <!-- Modern product catalog card with top visual area and floating stock badge -->
                                    <div class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white transition hover:border-primary-500/60 dark:border-white/10 dark:bg-gray-900">
                                        <!-- Top visual container: product image or two-letter initials with contrast stock badge -->
                                        <div class="relative h-32 w-full overflow-hidden border-b border-gray-100 dark:border-white/10">
                                            @if ($item['image_url'])
                                                <img
                                                    src="{{ $item['image_url'] }}"
                                                    alt="{{ $item['product_name'] }}"
                                                    class="h-full w-full object-cover"
                                                    loading="lazy"
                                                />
                                            @else
                                                <div class="flex h-full w-full items-center justify-center bg-gray-100 dark:bg-white/5">
                                                    <span class="select-none text-3xl font-bold tracking-wider text-gray-600 dark:text-gray-300">
                                                        {{ $item['initials'] }}
                                                    </span>
                                                </div>
                                            @endif

                                            @if ($this->has_inventory_module)
                                                <!-- Native Filament stock badge positioned cleanly at top-right without extra wrapper box -->
                                                <div class="absolute top-2.5 right-2.5">
                                                    <x-filament::badge :color="$item['stock_color']" size="sm">
                                                        {{ $item['stock_label'] }}
                                                    </x-filament::badge>
                                                </div>
                                            @endif
                                        </div>

                                        <!-- Product title, variant/SKU sub-line, pricing, and full-width add action -->
                                        <div class="flex flex-1 flex-col justify-between gap-3 p-4">
                                            <div class="space-y-1">
                                                <h4 class="line-clamp-2 text-sm font-semibold leading-snug text-gray-950 dark:text-white">
                                                    {{ $item['product_name'] }}
                                                </h4>
                                                <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                                                    @if ($item['variant_name'] !== '')
                                                        <span>{{ $item['variant_name'] }}</span>
                                                        <span class="mx-1">&bull;</span>
                                                    @endif
                                                    <span class="font-mono">{{ $item['sku'] }}</span>
                                                </p>
                                            </div>

                                            <div class="space-y-2.5 border-t border-gray-100 pt-3 dark:border-white/10">
                                                <div class="flex flex-wrap items-baseline gap-2">
                                                    <span class="text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                                        {{ $item['price_formatted'] }}
                                                    </span>
                                                    @if ($item['has_discount'])
                                                        <span class="text-xs tabular-nums line-through text-gray-400 dark:text-gray-500">
                                                            {{ $item['base_price_formatted'] }}
                                                        </span>
                                                    @endif
                                                </div>

                                                <x-filament::button
                                                    wire:click="addToCart({{ $item['variant_id'] }})"
                                                    :disabled="$this->has_inventory_module && $item['is_out_of_stock']"
                                                    icon="heroicon-m-plus"
                                                    color="primary"
                                                    size="sm"
                                                    class="w-full"
                                                >
                                                    Tambah ke Keranjang
                                                </x-filament::button>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-filament::section>
            </div>

            <!-- Right column: 4-column sticky cart summary, customer, spacious voucher input, and payment checkout -->
            <div class="lg:sticky lg:top-4 lg:col-span-4">
                <x-filament::section
                    heading="Keranjang & Pembayaran"
                    description="Atur kuantitas, terapkan voucher, lalu selesaikan pembayaran."
                >
                    <div class="space-y-5">
                        @if (! $this->cartSummary['has_items'])
                            <!-- Empty cart state -->
                            <div class="rounded-lg border border-dashed border-gray-300 p-6 text-center text-sm text-gray-500 dark:border-white/15 dark:text-gray-400">
                                Keranjang masih kosong. Pilih produk di sebelah kiri untuk memulai transaksi.
                            </div>
                        @else
                            <!-- Cart line items container with spacious two-tier rows and stepper controls -->
                            <div class="divide-y divide-gray-200 rounded-xl border border-gray-200 dark:divide-white/10 dark:border-white/10">
                                @foreach ($this->cartSummary['items'] as $cartItem)
                                    <!-- Single cart item two-tier row -->
                                    <div class="space-y-3 p-3.5">
                                        <!-- Top row: product thumbnail, full product name/variant, and explicit remove button -->
                                        <div class="flex items-start justify-between gap-3">
                                            <div class="flex min-w-0 flex-1 items-center gap-3">
                                                <!-- Mini product thumbnail or two-letter initials -->
                                                <div class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-gray-200 bg-gray-100 dark:border-white/10 dark:bg-white/5">
                                                    @if ($cartItem['image_url'])
                                                        <img
                                                            src="{{ $cartItem['image_url'] }}"
                                                            alt="{{ $cartItem['product_name'] }}"
                                                            class="h-full w-full object-cover"
                                                            loading="lazy"
                                                        />
                                                    @else
                                                        <span class="select-none text-xs font-bold tracking-wider text-gray-600 dark:text-gray-300">
                                                            {{ $cartItem['initials'] }}
                                                        </span>
                                                    @endif
                                                </div>

                                                <div class="min-w-0 flex-1">
                                                    <p class="text-sm font-medium leading-snug text-gray-950 dark:text-white">
                                                        {{ $cartItem['product_name'] }}
                                                    </p>
                                                    <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                                        @if ($cartItem['variant_name'] !== '')
                                                            <span>{{ $cartItem['variant_name'] }} &bull; </span>
                                                        @endif
                                                        <span>{{ $cartItem['formatted_unit_price'] }} / {{ $cartItem['unit'] }}</span>
                                                    </p>
                                                </div>
                                            </div>

                                            <x-filament::button
                                                type="button"
                                                wire:click="removeFromCart({{ $cartItem['variant_id'] }})"
                                                color="danger"
                                                size="xs"
                                                outlined
                                                class="shrink-0"
                                            >
                                                Hapus
                                            </x-filament::button>
                                        </div>

                                        <!-- Bottom row: quantity stepper control on the left and line subtotal on the right -->
                                        <div class="flex items-center justify-between gap-3 pt-1">
                                            <div class="flex items-center gap-2">
                                                @if (! $cartItem['allows_decimal'])
                                                    <!-- Cohesive whole-number stepper with disabled centered text input -->
                                                    <div class="inline-flex items-center overflow-hidden rounded-lg border border-gray-300 bg-white dark:border-white/15 dark:bg-gray-900">
                                                        <button
                                                            type="button"
                                                            wire:click="decrementCartItem({{ $cartItem['variant_id'] }})"
                                                            @disabled(! $cartItem['can_decrement'])
                                                            aria-label="Kurangi kuantitas"
                                                            class="flex h-8 w-8 items-center justify-center border-r border-gray-300 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/10"
                                                        >
                                                            &minus;
                                                        </button>

                                                        <input
                                                            type="text"
                                                            value="{{ $cartItem['qty_display'] }}"
                                                            disabled
                                                            readonly
                                                            aria-label="Kuantitas"
                                                            class="h-8 w-12 border-0 bg-gray-50 px-1 text-center text-sm font-semibold tabular-nums text-gray-950 focus:ring-0 disabled:cursor-default dark:bg-white/5 dark:text-white"
                                                        />

                                                        <button
                                                            type="button"
                                                            wire:click="incrementCartItem({{ $cartItem['variant_id'] }})"
                                                            @disabled(! $cartItem['can_increment'])
                                                            aria-label="Tambah kuantitas"
                                                            class="flex h-8 w-8 items-center justify-center border-l border-gray-300 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/10"
                                                        >
                                                            +
                                                        </button>
                                                    </div>
                                                @else
                                                    <!-- Decimal stepper with editable weight/volume numeric input -->
                                                    <div class="inline-flex items-center overflow-hidden rounded-lg border border-gray-300 bg-white dark:border-white/15 dark:bg-gray-900">
                                                        <button
                                                            type="button"
                                                            wire:click="decrementCartItem({{ $cartItem['variant_id'] }})"
                                                            @disabled(! $cartItem['can_decrement'])
                                                            aria-label="Kurangi kuantitas"
                                                            class="flex h-8 w-8 items-center justify-center border-r border-gray-300 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/10"
                                                        >
                                                            &minus;
                                                        </button>

                                                        <input
                                                            type="number"
                                                            step="0.01"
                                                            min="0.01"
                                                            value="{{ $cartItem['qty_display'] }}"
                                                            wire:change="updateCartItemQuantity({{ $cartItem['variant_id'] }}, $event.target.value)"
                                                            aria-label="Kuantitas"
                                                            class="h-8 w-16 border-0 bg-white px-1.5 text-center text-sm font-semibold tabular-nums text-gray-950 focus:ring-0 dark:bg-gray-900 dark:text-white"
                                                        />

                                                        <button
                                                            type="button"
                                                            wire:click="incrementCartItem({{ $cartItem['variant_id'] }})"
                                                            @disabled(! $cartItem['can_increment'])
                                                            aria-label="Tambah kuantitas"
                                                            class="flex h-8 w-8 items-center justify-center border-l border-gray-300 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40 dark:border-white/15 dark:text-gray-200 dark:hover:bg-white/10"
                                                        >
                                                            +
                                                        </button>
                                                    </div>
                                                @endif

                                                <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                                    {{ $cartItem['unit'] }}
                                                </span>
                                            </div>

                                            <p class="whitespace-nowrap text-right text-sm font-semibold tabular-nums text-gray-950 dark:text-white">
                                                {{ $cartItem['formatted_subtotal'] }}
                                            </p>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <!-- Customer and voucher inputs -->
                        <div class="space-y-4">
                            <!-- Optional customer selector -->
                            <div class="space-y-1.5">
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                    Pelanggan (Opsional)
                                </label>
                                <x-filament::input.wrapper class="w-full">
                                    <x-filament::input.select wire:model="contactId">
                                        <option value="">Walk-in Customer</option>
                                        @foreach ($this->customerOptions as $id => $name)
                                            <option value="{{ $id }}">{{ $name }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </div>

                            @if (count($this->tagOptions) > 0)
                                <!-- Optional Tag / Division selector pre-filled from tenant default POS tag -->
                                <div class="space-y-1.5">
                                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Tag / Divisi (Opsional)
                                    </label>
                                    <x-filament::input.wrapper class="w-full">
                                        <x-filament::input.select wire:model="selectedTagId">
                                            <option value="">Tanpa Tag / Divisi</option>
                                            @foreach ($this->tagOptions as $id => $name)
                                                <option value="{{ $id }}">{{ $name }}</option>
                                            @endforeach
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                </div>
                            @endif

                            <!-- Proportional full-width voucher code input row -->
                            <div class="space-y-1.5">
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                    Kode Voucher
                                </label>
                                <div class="flex w-full items-center gap-2">
                                    <x-filament::input.wrapper class="min-w-0 flex-1">
                                        <x-filament::input
                                            type="text"
                                            wire:model="voucherCode"
                                            placeholder="Kode voucher..."
                                        />
                                    </x-filament::input.wrapper>

                                    <x-filament::button
                                        wire:click="applyVoucher"
                                        color="gray"
                                        size="md"
                                        class="shrink-0"
                                    >
                                        Terapkan
                                    </x-filament::button>

                                    @if ($appliedVoucherCode)
                                        <x-filament::button
                                            wire:click="clearVoucher"
                                            color="danger"
                                            size="md"
                                            class="shrink-0"
                                        >
                                            Hapus
                                        </x-filament::button>
                                    @endif
                                </div>

                                @if ($voucherFeedback !== '')
                                    <p class="text-xs {{ $voucherFeedbackValid ? 'text-success-600 dark:text-success-400' : 'text-danger-600 dark:text-danger-400' }}">
                                        {{ $voucherFeedback }}
                                    </p>
                                @endif
                            </div>
                        </div>

                        <!-- Financial totals summary card pre-computed via bcmath -->
                        <div class="space-y-2.5 rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm dark:border-white/10 dark:bg-white/5">
                            <div class="flex items-center justify-between gap-4 text-gray-600 dark:text-gray-400">
                                <span>Subtotal</span>
                                <span class="text-right tabular-nums whitespace-nowrap">{{ $this->cartSummary['formatted_subtotal'] }}</span>
                            </div>
                            <div class="flex items-center justify-between gap-4 text-gray-600 dark:text-gray-400">
                                <span>Total Diskon</span>
                                <span class="text-right tabular-nums whitespace-nowrap">-{{ $this->cartSummary['formatted_discount_total'] }}</span>
                            </div>
                            <div class="flex items-center justify-between gap-4 text-gray-600 dark:text-gray-400">
                                <span>Pajak ({{ $this->cartSummary['tax_rate_label'] }})</span>
                                <span class="text-right tabular-nums whitespace-nowrap">{{ $this->cartSummary['formatted_tax_total'] }}</span>
                            </div>
                            <div class="mt-2.5 flex items-center justify-between gap-4 border-t border-gray-200 pt-2.5 text-base font-semibold text-gray-950 dark:border-white/10 dark:text-white">
                                <span>Grand Total</span>
                                <span class="text-right tabular-nums whitespace-nowrap">{{ $this->cartSummary['formatted_grand_total'] }}</span>
                            </div>
                        </div>

                        <!-- Payment controls and checkout submission -->
                        <div class="space-y-4">
                            <!-- Manual payment method cards (always available) -->
                            <div class="space-y-2">
                                <label class="block text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-400">
                                    Tunai / Manual
                                </label>
                                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    @foreach ($this->paymentSelectorConfig['manual_methods'] as $method)
                                        <button
                                            type="button"
                                            wire:click="selectPaymentMethod('{{ $method['value'] }}')"
                                            class="flex flex-col items-start rounded-xl border p-2.5 text-left transition {{ $this->paymentMethod === $method['value'] ? 'border-primary-600 bg-primary-50/70 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:ring-primary-400' : 'border-gray-200 bg-white hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:hover:border-white/20' }}"
                                        >
                                            <span class="text-xs font-semibold text-gray-950 dark:text-white">
                                                {{ $method['label'] }}
                                            </span>
                                            <span class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                                {{ $method['subtitle'] }}
                                            </span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>

                            @if ($this->paymentSelectorConfig['has_online'])
                                <!-- Direct-to-Channel BYOG Midtrans online payment cards -->
                                <div class="space-y-2">
                                    <label class="block text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-400">
                                        Pembayaran Online (Midtrans BYOG)
                                    </label>
                                    <div class="grid grid-cols-2 gap-2">
                                        @foreach ($this->paymentSelectorConfig['online_methods'] as $onlineMethod)
                                            <button
                                                type="button"
                                                wire:click="selectPaymentMethod('{{ $onlineMethod['value'] }}')"
                                                class="flex flex-col items-start rounded-xl border p-2.5 text-left transition {{ $this->paymentMethod === $onlineMethod['value'] ? 'border-primary-600 bg-primary-50/70 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:ring-primary-400' : 'border-gray-200 bg-white hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:hover:border-white/20' }}"
                                            >
                                                <span class="text-xs font-semibold leading-snug text-gray-950 dark:text-white">
                                                    {{ $onlineMethod['label'] }}
                                                </span>
                                                <span class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                                    {{ $onlineMethod['subtitle'] }}
                                                </span>
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @if ($this->hasAccountingModule)
                                <!-- Optional accounting asset account when accounting module is active -->
                                <div class="space-y-1.5">
                                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Akun Kas / Bank (Akuntansi)
                                    </label>
                                    <x-filament::input.wrapper class="w-full">
                                        <x-filament::input.select wire:model="paymentAccountId">
                                            @foreach ($this->paymentAccountOptions as $id => $label)
                                                <option value="{{ $id }}">{{ $label }}</option>
                                            @endforeach
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                </div>
                            @endif

                            <!-- Order notes -->
                            <div class="space-y-1.5">
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                    Catatan Pesanan (Opsional)
                                </label>
                                <x-filament::input.wrapper class="w-full">
                                    <x-filament::input
                                        type="text"
                                        wire:model="orderNotes"
                                        placeholder="Catatan tambahan..."
                                    />
                                </x-filament::input.wrapper>
                            </div>

                            <!-- Primary checkout submit button -->
                            <x-filament::button
                                wire:click="checkout"
                                :disabled="! $this->cartSummary['has_items']"
                                icon="heroicon-m-banknotes"
                                color="primary"
                                class="w-full"
                            >
                                Lanjutkan &amp; Bayar
                            </x-filament::button>
                        </div>
                    </div>
                </x-filament::section>
            </div>
        </div>
        </div>
    @endif
</x-filament-panels::page>
