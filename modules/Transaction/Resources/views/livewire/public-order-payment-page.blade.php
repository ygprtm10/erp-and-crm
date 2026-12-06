<!-- Guest-accessible public order payment portal built strictly with native Filament 5 Blade components (Zero PHP in Blade) -->
<x-filament-panels::page>
    @include('platform::components.midtrans-snap-assets')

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
                this.snapError = null;
                await helper.open({
                    snapToken: payload?.snapToken || '',
                    clientKey: payload?.clientKey || '',
                    snapJsUrl: payload?.snapJsUrl || '',
                    paymentUrl: payload?.paymentUrl || '',
                    onSuccess: () => { $wire.refreshOrderState(); },
                    onPending: () => { $wire.refreshOrderState(); },
                    onError: () => { $wire.refreshOrderState(); },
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
        <!-- Top merchant identity, order metadata, and live payment status badge -->
        <x-filament::section>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="space-y-1">
                    <p class="text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                        Pembayaran Pesanan Resmi
                    </p>
                    <h1 class="text-xl font-bold tracking-tight text-gray-950 sm:text-2xl dark:text-white">
                        {{ $this->companyName }}
                    </h1>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        No. Order:
                        <span class="font-mono font-semibold text-gray-950 dark:text-white">{{ $this->orderSummary['order_number'] }}</span>
                        <span class="mx-1.5 text-gray-400 dark:text-gray-500">&bull;</span>
                        <span>{{ $this->orderSummary['created_at_label'] }}</span>
                    </p>
                </div>

                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <x-filament::button
                        tag="a"
                        :href="$this->invoicePdfUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        color="gray"
                        size="sm"
                        icon="heroicon-m-document-arrow-down"
                    >
                        Unduh Invoice PDF
                    </x-filament::button>
                    <x-filament::badge :color="$this->orderSummary['payment_badge_color']" size="lg">
                        {{ $this->orderSummary['payment_status_label'] }}
                    </x-filament::badge>
                </div>
            </div>
        </x-filament::section>

        <!-- Responsive two-column layout: billing summary on the left, state-locked payment workspace on the right -->
        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
            <!-- Left column: itemized order breakdown and payment confirmation history -->
            <div class="space-y-6 lg:col-span-5">
                <x-filament::section
                    heading="Ringkasan Tagihan"
                    icon="heroicon-o-receipt-percent"
                >
                    <div class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($this->orderSummary['items'] as $item)
                            <div class="flex items-start justify-between gap-4 py-3 first:pt-0">
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-gray-950 dark:text-white">
                                        {{ $item['name'] }}
                                    </p>
                                    <p class="mt-0.5 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                        {{ $item['qty'] }} {{ $item['unit'] }} &times; {{ $item['formatted_unit_price'] }}
                                    </p>
                                </div>
                                <span class="shrink-0 text-sm font-semibold tabular-nums text-gray-950 dark:text-white">
                                    {{ $item['formatted_subtotal'] }}
                                </span>
                            </div>
                        @endforeach
                    </div>

                    <div class="mt-4 space-y-2.5 border-t border-gray-200 pt-4 text-sm tabular-nums dark:border-white/10">
                        <div class="flex items-center justify-between text-gray-600 dark:text-gray-400">
                            <span>Subtotal</span>
                            <span>{{ $this->orderSummary['formatted_subtotal'] }}</span>
                        </div>

                        @if ($this->orderSummary['has_discount'])
                            <div class="flex items-center justify-between text-success-600 dark:text-success-400">
                                <span>Diskon</span>
                                <span>-{{ $this->orderSummary['formatted_discount'] }}</span>
                            </div>
                        @endif

                        @if ($this->orderSummary['has_tax'])
                            <div class="flex items-center justify-between text-gray-600 dark:text-gray-400">
                                <span>Pajak</span>
                                <span>{{ $this->orderSummary['formatted_tax'] }}</span>
                            </div>
                        @endif

                        <div class="flex items-center justify-between border-t border-gray-200 pt-2.5 font-semibold text-gray-950 dark:border-white/10 dark:text-white">
                            <span>Total Tagihan</span>
                            <span>{{ $this->orderSummary['formatted_grand_total'] }}</span>
                        </div>

                        <div class="flex items-center justify-between text-gray-600 dark:text-gray-400">
                            <span>Sudah Dibayar</span>
                            <span>{{ $this->orderSummary['formatted_paid_total'] }}</span>
                        </div>

                        <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-gray-50/70 px-3.5 py-3 text-base font-bold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <span>Sisa Tagihan</span>
                            <span>{{ $this->orderSummary['formatted_remaining_balance'] }}</span>
                        </div>
                    </div>
                </x-filament::section>

                @if (count($this->orderSummary['proof_history']) > 0 && $this->paymentViewState !== 'paid')
                    <!-- Historical manual proof submissions for customer transparency -->
                    <x-filament::section
                        heading="Riwayat Konfirmasi Pembayaran"
                        icon="heroicon-o-document-check"
                    >
                        <div class="space-y-3">
                            @foreach ($this->orderSummary['proof_history'] as $history)
                                <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-3.5 text-xs dark:border-white/10 dark:bg-white/5">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-semibold text-gray-950 dark:text-white">
                                            {{ $history['method_label'] }}
                                        </span>
                                        @if ($history['status'] === 'paid')
                                            <x-filament::badge color="success" size="sm">
                                                {{ $history['status_label'] }}
                                            </x-filament::badge>
                                        @elseif ($history['status'] === 'rejected')
                                            <x-filament::badge color="danger" size="sm">
                                                {{ $history['status_label'] }}
                                            </x-filament::badge>
                                        @else
                                            <x-filament::badge color="warning" size="sm">
                                                {{ $history['status_label'] }}
                                            </x-filament::badge>
                                        @endif
                                    </div>
                                    <p class="mt-1.5 tabular-nums text-gray-700 dark:text-gray-300">
                                        Nominal: <span class="font-semibold">{{ $history['formatted_amount'] }}</span>
                                        &bull; Pengirim: {{ $history['sender_name'] }}
                                    </p>
                                    <p class="mt-0.5 text-gray-500 dark:text-gray-400">
                                        Diunggah: {{ $history['uploaded_at_label'] }}
                                    </p>
                                    @if ($history['rejection_reason'])
                                        <p class="mt-2 rounded-lg border border-danger-200 bg-danger-50 px-2.5 py-1.5 font-medium text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                                            Alasan Penolakan: {{ $history['rejection_reason'] }}
                                        </p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                @endif
            </div>

            <!-- Right column: mutually exclusive 4-state payment panel -->
            <div class="space-y-6 lg:col-span-7">
                @if ($this->paymentViewState === 'paid')
                    <!-- State A: Order is settled (Lunas) with confirmed payment ledger -->
                    <x-filament::section
                        heading="Pembayaran Lunas"
                        description="Terima kasih, pembayaran untuk pesanan ini telah diterima dan terkonfirmasi langsung ke akun resmi merchant."
                        icon="heroicon-o-check-circle"
                    >
                        <x-slot name="headerEnd">
                            <x-filament::badge color="success">
                                Lunas
                            </x-filament::badge>
                        </x-slot>

                        <div class="space-y-3">
                            @foreach ($this->orderSummary['confirmed_payments'] as $confirmed)
                                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                    <div class="space-y-0.5">
                                        <p class="text-sm font-semibold text-gray-950 dark:text-white">
                                            {{ $confirmed['method_label'] }}
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ $confirmed['paid_at_label'] }}
                                            @if ($confirmed['gateway_reference'])
                                                &bull; Ref: <span class="font-mono">{{ $confirmed['gateway_reference'] }}</span>
                                            @endif
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">
                                            {{ $confirmed['formatted_amount'] }}
                                        </span>
                                        <x-filament::badge color="success" size="sm">
                                            Lunas
                                        </x-filament::badge>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </x-filament::section>
                @elseif ($this->paymentViewState === 'cancelled')
                    <!-- Cancelled order state preventing any new payments -->
                    <x-filament::section
                        heading="Pesanan Dibatalkan"
                        description="Pesanan ini telah dibatalkan sehingga tidak dapat menerima pembayaran baru."
                        icon="heroicon-o-x-circle"
                    >
                        <x-slot name="headerEnd">
                            <x-filament::badge color="danger">
                                Dibatalkan
                            </x-filament::badge>
                        </x-slot>

                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Silakan hubungi {{ $this->companyName }} apabila Anda memerlukan pesanan baru.
                        </p>
                    </x-filament::section>
                @elseif ($this->paymentViewState === 'pending_midtrans' && $this->activePendingMidtransPayment !== null)
                    <!-- State B: Locked active Midtrans Snap payment panel (method switcher and selector hidden) -->
                    <div
                        wire:key="public-midtrans-lock-{{ $this->activePendingMidtransPayment['payment_id'] }}"
                        x-data="{
                            expiresAtIso: @js($this->activePendingMidtransPayment['expires_at_iso'] ?? null),
                            isServerExpired: @js($this->activePendingMidtransPayment['is_expired'] ?? false),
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
                    >
                        <x-filament::section
                            heading="Status Pembayaran Midtrans Snap"
                            :description="'Order ' . $this->orderSummary['order_number'] . ' • Ref: ' . ($this->activePendingMidtransPayment['gateway_reference'] ?? '-')"
                            icon="heroicon-o-credit-card"
                        >
                            <x-slot name="headerEnd">
                                <x-filament::badge color="warning">
                                    Menunggu Pembayaran
                                </x-filament::badge>
                            </x-slot>

                            <!-- 3-card summary grid matching POS Snap status layout -->
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                        Total Tagihan
                                    </p>
                                    <p class="mt-1.5 text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                                        {{ $this->activePendingMidtransPayment['formatted_amount'] }}
                                    </p>
                                </div>

                                <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                        Metode &amp; Status
                                    </p>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-semibold text-gray-950 dark:text-white">
                                            {{ $this->activePendingMidtransPayment['channel_label'] }}
                                        </span>
                                        <x-filament::badge color="warning" size="sm">
                                            Pending
                                        </x-filament::badge>
                                    </div>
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
                                    @if (! empty($this->activePendingMidtransPayment['expires_at_formatted']))
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            <span x-show="! isCountdownExpired">Berlaku hingga {{ $this->activePendingMidtransPayment['expires_at_formatted'] }}</span>
                                            <span x-show="isCountdownExpired" x-cloak class="font-medium text-danger-600 dark:text-danger-400">Waktu Habis</span>
                                        </p>
                                    @endif
                                </div>
                            </div>

                            <!-- Inline Snap script or gateway warning banner -->
                            @if ($this->onlineErrorMessage)
                                <div class="mt-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                                    {{ $this->onlineErrorMessage }}
                                </div>
                            @endif

                            <div
                                x-show="snapError"
                                x-cloak
                                class="mt-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300"
                            >
                                <span x-text="snapError"></span>
                            </div>

                            @if ($this->activePendingMidtransPayment['qris_string'])
                                <!-- Core API QRIS instructions when applicable -->
                                <div class="mt-4 space-y-2 rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                    <p class="text-xs font-semibold text-gray-700 dark:text-gray-300">
                                        Scan QRIS (Berlaku hingga {{ $this->activePendingMidtransPayment['expires_at_label'] ?? '-' }})
                                    </p>
                                    @if ($this->activePendingMidtransPayment['qris_image_url'])
                                        <img
                                            src="{{ $this->activePendingMidtransPayment['qris_image_url'] }}"
                                            alt="QRIS {{ $this->orderSummary['order_number'] }}"
                                            class="mx-auto h-44 w-44 rounded-lg border border-gray-200 object-contain dark:border-white/10"
                                        />
                                    @endif
                                    <p class="break-all font-mono text-xs text-gray-600 dark:text-gray-400">
                                        {{ $this->activePendingMidtransPayment['qris_string'] }}
                                    </p>
                                </div>
                            @endif

                            @if ($this->activePendingMidtransPayment['va_number'])
                                <!-- Core API Virtual Account copy block when applicable -->
                                <div x-data="{ copied: false }" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                    <div>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ $this->activePendingMidtransPayment['va_bank'] }} Virtual Account
                                        </p>
                                        <p class="mt-0.5 font-mono text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                            {{ $this->activePendingMidtransPayment['va_number'] }}
                                        </p>
                                    </div>
                                    <x-filament::button
                                        type="button"
                                        size="xs"
                                        color="gray"
                                        outlined
                                        icon="heroicon-m-clipboard-document"
                                        data-copy-value="{{ $this->activePendingMidtransPayment['va_number'] }}"
                                        x-on:click.prevent="navigator.clipboard?.writeText($el.dataset.copyValue || ''); copied = true; setTimeout(() => copied = false, 2000)"
                                    >
                                        <span x-show="! copied">Salin No. VA</span>
                                        <span x-show="copied" x-cloak>Tersalin</span>
                                    </x-filament::button>
                                </div>
                            @endif

                            <!-- Action bar: 1 primary CTA + secondary actions on left, customer cancel on right -->
                            <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($this->activePendingMidtransPayment['snap_token'])
                                        <x-filament::button
                                            type="button"
                                            color="primary"
                                            size="sm"
                                            icon="heroicon-m-credit-card"
                                            data-snap-token="{{ $this->activePendingMidtransPayment['snap_token'] }}"
                                            data-client-key="{{ $this->activePendingMidtransPayment['snap_client_key'] }}"
                                            data-snap-js-url="{{ $this->activePendingMidtransPayment['snap_js_url'] }}"
                                            data-payment-url="{{ $this->activePendingMidtransPayment['payment_url'] ?? '' }}"
                                            x-on:click.prevent="reopenFromButton($el)"
                                            x-bind:disabled="isCountdownExpired || loadingSnap"
                                        >
                                            <span x-show="! loadingSnap">Buka Ulang Modal Snap</span>
                                            <span x-show="loadingSnap" x-cloak>Memuat Midtrans...</span>
                                        </x-filament::button>
                                    @endif

                                    @if ($this->activePendingMidtransPayment['payment_url'])
                                        <x-filament::button
                                            tag="a"
                                            :href="$this->activePendingMidtransPayment['payment_url']"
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
                                        wire:click="refreshOrderState"
                                        outlined
                                        color="gray"
                                        size="sm"
                                        icon="heroicon-m-arrow-path"
                                    >
                                        Cek Status
                                    </x-filament::button>
                                </div>

                                <x-filament::button
                                    type="button"
                                    wire:click="cancelActivePendingPayment"
                                    wire:confirm="Batalkan pembayaran Midtrans yang sedang berjalan agar Anda dapat memilih metode pembayaran lain?"
                                    outlined
                                    color="danger"
                                    size="sm"
                                    icon="heroicon-m-x-circle"
                                >
                                    Batalkan Pembayaran
                                </x-filament::button>
                            </div>
                        </x-filament::section>
                    </div>
                @elseif ($this->paymentViewState === 'waiting_verification' && $this->activeWaitingManualPayment !== null)
                    <!-- State C: Manual payment proof uploaded and awaiting seller verification (prevents duplicate uploads) -->
                    <x-filament::section
                        heading="Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual"
                        description="Pembayaran Anda sedang ditinjau oleh tim penjual. Status pesanan akan otomatis diperbarui setelah dikonfirmasi."
                        icon="heroicon-o-clock"
                    >
                        <x-slot name="headerEnd">
                            <x-filament::badge color="warning">
                                Menunggu Verifikasi
                            </x-filament::badge>
                        </x-slot>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                    Metode Tujuan
                                </p>
                                <p class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $this->activeWaitingManualPayment['method_label'] }}
                                </p>
                                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $this->activeWaitingManualPayment['type_label'] }}
                                    @if ($this->activeWaitingManualPayment['account_number'])
                                        &bull; <span class="font-mono">{{ $this->activeWaitingManualPayment['account_number'] }}</span>
                                    @endif
                                </p>
                            </div>

                            <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                    Nominal Transfer
                                </p>
                                <p class="mt-1 text-lg font-bold tabular-nums text-gray-950 dark:text-white">
                                    {{ $this->activeWaitingManualPayment['formatted_amount'] }}
                                </p>
                                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                    Pengirim: {{ $this->activeWaitingManualPayment['sender_name'] }} &bull; {{ $this->activeWaitingManualPayment['uploaded_at_label'] }}
                                </p>
                            </div>
                        </div>

                        @if ($this->activeWaitingManualPayment['sender_note'])
                            <p class="mt-4 rounded-xl border border-gray-200 bg-gray-50/70 px-4 py-3 text-xs text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">
                                Catatan Pengirim: {{ $this->activeWaitingManualPayment['sender_note'] }}
                            </p>
                        @endif
                    </x-filament::section>
                @else
                    <!-- State D: Ready to select payment method (Midtrans BYOG channels and/or manual bank/QRIS) -->
                    @if ($this->orderSummary['latest_rejected_reason'])
                        <!-- Seller rejection feedback alert prompting customer re-upload -->
                        <div class="rounded-xl border border-danger-200 bg-danger-50 px-4 py-3.5 text-sm text-danger-800 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-200">
                            <p class="font-semibold">Bukti Pembayaran Sebelumnya Ditolak</p>
                            <p class="mt-0.5 text-xs">
                                Alasan: {{ $this->orderSummary['latest_rejected_reason'] }}
                            </p>
                        </div>
                    @endif

                    @if ($this->hasOnlineOptions && count($this->manualMethods) > 0)
                        <!-- Native Filament tabs switching between BYOG Midtrans and manual transfer/QRIS -->
                        <x-filament::tabs label="Metode Pembayaran">
                            <x-filament::tabs.item
                                :active="$this->selectedPaymentMode === 'midtrans'"
                                wire:click="selectPaymentMode('midtrans')"
                                icon="heroicon-m-bolt"
                            >
                                Bayar Otomatis (Midtrans)
                            </x-filament::tabs.item>

                            <x-filament::tabs.item
                                :active="$this->selectedPaymentMode === 'manual'"
                                wire:click="selectPaymentMode('manual')"
                                icon="heroicon-m-building-library"
                            >
                                Transfer Bank &amp; QRIS Manual
                            </x-filament::tabs.item>
                        </x-filament::tabs>
                    @endif

                    @if ($this->hasOnlineOptions && $this->selectedPaymentMode === 'midtrans')
                        <!-- BYOG Midtrans Direct-to-Channel Snap selector card -->
                        <x-filament::section
                            heading="Pilih Metode Pembayaran"
                            :description="'Diproses langsung ke akun Midtrans resmi milik ' . $this->companyName . '.'"
                            icon="heroicon-o-credit-card"
                        >
                            @if ($this->onlineErrorMessage)
                                <div class="mb-4 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                                    {{ $this->onlineErrorMessage }}
                                </div>
                            @endif

                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                @foreach ($this->onlineOptions['core_channels'] as $channel)
                                    <button
                                        type="button"
                                        wire:click="selectSnapChannel('{{ $channel['value'] }}')"
                                        class="flex items-center justify-between rounded-xl border px-4 py-3.5 text-left text-sm font-medium transition {{ $this->selectedSnapChannel === $channel['value'] ? 'border-primary-600 bg-primary-50/70 text-gray-950 ring-1 ring-primary-600 dark:border-primary-400 dark:bg-primary-500/10 dark:text-white dark:ring-primary-400' : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-white/20' }}"
                                    >
                                        <span>{{ $channel['label'] }}</span>
                                        <span class="h-3 w-3 shrink-0 rounded-full {{ $this->selectedSnapChannel === $channel['value'] ? 'bg-primary-600 dark:bg-primary-400' : 'border border-gray-300 bg-white dark:border-white/20 dark:bg-transparent' }}"></span>
                                    </button>
                                @endforeach
                            </div>

                            <div class="mt-5 flex justify-end border-t border-gray-200 pt-4 dark:border-white/10">
                                <x-filament::button
                                    type="button"
                                    wire:click="payViaSelectedSnapChannel"
                                    wire:loading.attr="disabled"
                                    wire:target="payViaSelectedSnapChannel,payViaMidtrans"
                                    color="primary"
                                    icon="heroicon-m-arrow-right-circle"
                                    class="w-full justify-center sm:w-auto"
                                >
                                    <span wire:loading.remove wire:target="payViaSelectedSnapChannel,payViaMidtrans">
                                        Lanjutkan Pembayaran
                                    </span>
                                    <span wire:loading wire:target="payViaSelectedSnapChannel,payViaMidtrans">
                                        Mempersiapkan Pembayaran...
                                    </span>
                                </x-filament::button>
                            </div>
                        </x-filament::section>
                    @elseif (count($this->manualMethods) > 0 && (! $this->hasOnlineOptions || $this->selectedPaymentMode === 'manual'))
                        <!-- Direct tenant bank transfer & static QRIS cards plus proof upload form -->
                        <x-filament::section
                            heading="Transfer Bank & QRIS Statis Langsung ke Penjual"
                            description="Silakan transfer sesuai sisa tagihan ke salah satu tujuan di bawah ini, lalu unggah bukti pembayaran Anda."
                            icon="heroicon-o-building-library"
                        >
                            <div class="space-y-4">
                                @foreach ($this->manualMethods as $method)
                                    <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-white/10 dark:bg-white/5">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <div class="flex items-center gap-2">
                                                <span class="text-sm font-semibold text-gray-950 dark:text-white">
                                                    {{ $method['label'] }}
                                                </span>
                                                @if ($method['is_primary'])
                                                    <x-filament::badge color="primary" size="sm">
                                                        Utama
                                                    </x-filament::badge>
                                                @endif
                                            </div>
                                            <x-filament::badge color="gray" size="sm">
                                                {{ $method['type_label'] }}
                                            </x-filament::badge>
                                        </div>

                                        @if ($method['type'] === 'bank_transfer')
                                            <div x-data="{ copied: false }" class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white px-4 py-3 dark:border-white/10 dark:bg-gray-900">
                                                <div>
                                                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400">
                                                        {{ $method['bank_name'] }} &bull; a.n. {{ $method['account_holder'] }}
                                                    </p>
                                                    <p class="mt-0.5 font-mono text-base font-bold tabular-nums text-gray-950 dark:text-white">
                                                        {{ $method['account_number'] }}
                                                    </p>
                                                </div>
                                                @if ($method['account_number'])
                                                    <x-filament::button
                                                        type="button"
                                                        size="xs"
                                                        color="gray"
                                                        outlined
                                                        icon="heroicon-m-clipboard-document"
                                                        data-copy-value="{{ $method['account_number'] }}"
                                                        x-on:click.prevent="navigator.clipboard?.writeText($el.dataset.copyValue || ''); copied = true; setTimeout(() => copied = false, 2000)"
                                                    >
                                                        <span x-show="! copied">Salin Rekening</span>
                                                        <span x-show="copied" x-cloak>Tersalin</span>
                                                    </x-filament::button>
                                                @endif
                                            </div>
                                        @else
                                            <div class="mt-3 space-y-2 rounded-lg border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                                                <p class="text-xs font-medium text-gray-600 dark:text-gray-300">
                                                    Merchant: <span class="font-semibold text-gray-950 dark:text-white">{{ $method['account_holder'] }}</span>
                                                    @if ($method['qris_nmid'])
                                                        &bull; NMID: <span class="font-mono">{{ $method['qris_nmid'] }}</span>
                                                    @endif
                                                </p>
                                                @if ($method['qris_image_url'])
                                                    <div class="flex flex-col items-center gap-2 py-2">
                                                        <img
                                                            src="{{ $method['qris_image_url'] }}"
                                                            alt="QRIS {{ $method['label'] }}"
                                                            class="max-h-60 rounded-lg border border-gray-200 object-contain dark:border-white/10"
                                                        />
                                                        <x-filament::button
                                                            tag="a"
                                                            :href="$method['qris_image_url']"
                                                            download
                                                            size="xs"
                                                            color="gray"
                                                            outlined
                                                            icon="heroicon-m-arrow-down-tray"
                                                        >
                                                            Unduh Gambar QRIS
                                                        </x-filament::button>
                                                    </div>
                                                @endif
                                            </div>
                                        @endif

                                        @if ($method['instructions'])
                                            <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">
                                                {{ $method['instructions'] }}
                                            </p>
                                        @endif
                                    </div>
                                @endforeach

                                <!-- Proof upload and verification submission form -->
                                <form wire:submit="submitManualProof" class="space-y-4 border-t border-gray-200 pt-5 dark:border-white/10">
                                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                                        Konfirmasi &amp; Unggah Bukti Pembayaran
                                    </h3>

                                    @if ($this->proofSuccessMessage)
                                        <div class="rounded-xl border border-success-200 bg-success-50 px-4 py-3 text-sm font-semibold text-success-800 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-200">
                                            {{ $this->proofSuccessMessage }}
                                        </div>
                                    @endif

                                    @if ($this->proofErrorMessage)
                                        <div class="rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-xs font-medium text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                                            {{ $this->proofErrorMessage }}
                                        </div>
                                    @endif

                                    <div class="space-y-1.5">
                                        <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                            Tujuan Pembayaran *
                                        </label>
                                        <x-filament::input.wrapper>
                                            <x-filament::input.select wire:model="manualPaymentMethodId" required>
                                                @foreach ($this->manualMethods as $method)
                                                    <option value="{{ $method['id'] }}">
                                                        {{ $method['label'] }} ({{ $method['type_label'] }})
                                                    </option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>
                                        @error('manualPaymentMethodId')
                                            <p class="text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <div class="space-y-1.5">
                                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                                Nominal Transfer (IDR) *
                                            </label>
                                            <x-filament::input.wrapper>
                                                <x-filament::input
                                                    type="number"
                                                    step="1"
                                                    min="1"
                                                    wire:model="manualAmount"
                                                    required
                                                    class="tabular-nums"
                                                />
                                            </x-filament::input.wrapper>
                                            @error('manualAmount')
                                                <p class="text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        <div class="space-y-1.5">
                                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                                Nama Pengirim / Pemilik Rekening *
                                            </label>
                                            <x-filament::input.wrapper>
                                                <x-filament::input
                                                    type="text"
                                                    wire:model="senderName"
                                                    required
                                                    placeholder="Contoh: Budi Santoso"
                                                />
                                            </x-filament::input.wrapper>
                                            @error('senderName')
                                                <p class="text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    </div>

                                    <div class="space-y-1.5">
                                        <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                            Catatan Tambahan (Opsional)
                                        </label>
                                        <x-filament::input.wrapper>
                                            <x-filament::input
                                                type="text"
                                                wire:model="senderNote"
                                                placeholder="Misal: Transfer via BCA Mobile pukul 14:20"
                                            />
                                        </x-filament::input.wrapper>
                                        @error('senderNote')
                                            <p class="text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div class="space-y-1.5">
                                        <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                            Foto / Screenshot Bukti Transfer (JPG/PNG/WEBP, maks. 2 MB) *
                                        </label>
                                        <input
                                            type="file"
                                            wire:model="proofImage"
                                            accept="image/jpeg,image/png,image/webp"
                                            required
                                            class="block w-full rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-xs text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-primary-600 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-primary-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-300"
                                        />
                                        @error('proofImage')
                                            <p class="text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div class="flex justify-end pt-2">
                                        <x-filament::button
                                            type="submit"
                                            wire:loading.attr="disabled"
                                            wire:target="submitManualProof,proofImage"
                                            color="primary"
                                            icon="heroicon-m-paper-airplane"
                                            class="w-full justify-center sm:w-auto"
                                        >
                                            <span wire:loading.remove wire:target="submitManualProof,proofImage">
                                                Kirim Bukti Pembayaran
                                            </span>
                                            <span wire:loading wire:target="submitManualProof,proofImage">
                                                Mengunggah Bukti Pembayaran...
                                            </span>
                                        </x-filament::button>
                                    </div>
                                </form>
                            </div>
                        </x-filament::section>
                    @else
                        <!-- Fallback when neither online gateway nor manual bank/QRIS methods are active -->
                        <x-filament::section
                            heading="Metode Pembayaran Belum Tersedia"
                            icon="heroicon-o-information-circle"
                        >
                            <p class="text-sm text-gray-600 dark:text-gray-400">
                                Penjual belum mengaktifkan rekening bank, QRIS statis, atau payment gateway untuk menerima pembayaran mandiri. Silakan hubungi {{ $this->companyName }}.
                            </p>
                        </x-filament::section>
                    @endif
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
