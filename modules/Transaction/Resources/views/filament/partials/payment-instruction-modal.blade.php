<!-- Uniform payment instruction modal content for Snap, QRIS, and Bank Virtual Account using native Filament 5 components -->
<div class="space-y-4">
    <!-- Top summary grid showing channel, reference, and formatted amount -->
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <x-filament::fieldset label="Kanal Pembayaran">
            <x-filament::badge color="primary">
                {{ $instruction['channel_label'] }}
            </x-filament::badge>
        </x-filament::fieldset>

        <x-filament::fieldset label="Referensi">
            <p class="font-mono text-xs font-semibold text-gray-950 dark:text-white">
                {{ $instruction['gateway_reference'] }}
            </p>
        </x-filament::fieldset>

        <x-filament::fieldset label="Total Tagihan">
            <p class="text-base font-bold tabular-nums text-gray-950 dark:text-white">
                {{ $instruction['formatted_amount'] }}
            </p>
        </x-filament::fieldset>
    </div>

    @if ($instruction['payment_mode'] === 'snap')
        <!-- Snap pop-up trigger and fallback payment page URL -->
        <div
            x-data="{
                loadingSnap: false,
                openSnap() {
                    const token = @js($instruction['snap_token']);
                    const clientKey = @js($instruction['snap_client_key']);
                    const scriptUrl = @js($instruction['snap_js_url']);
                    if (! token) return;
                    if (window.snap && typeof window.snap.pay === 'function') {
                        window.snap.pay(token);
                        return;
                    }
                    if (! scriptUrl || ! clientKey) return;
                    this.loadingSnap = true;
                    const script = document.createElement('script');
                    script.src = scriptUrl;
                    script.setAttribute('data-client-key', clientKey);
                    script.onload = () => {
                        this.loadingSnap = false;
                        if (window.snap && typeof window.snap.pay === 'function') {
                            window.snap.pay(token);
                        }
                    };
                    script.onerror = () => { this.loadingSnap = false; };
                    document.head.appendChild(script);
                }
            }"
            class="flex flex-wrap items-center justify-end gap-3"
        >
            @if ($instruction['snap_token'] !== '' && $instruction['snap_client_key'] !== '')
                <x-filament::button
                    type="button"
                    x-on:click="openSnap()"
                    icon="heroicon-m-credit-card"
                    color="primary"
                >
                    <span x-show="! loadingSnap">Bayar via Snap Pop-up</span>
                    <span x-show="loadingSnap" x-cloak>Memuat Midtrans...</span>
                </x-filament::button>
            @endif

            @if ($instruction['payment_url'] !== '')
                <x-filament::button
                    tag="a"
                    :href="$instruction['payment_url']"
                    target="_blank"
                    rel="noopener noreferrer"
                    icon="heroicon-m-arrow-top-right-on-square"
                    color="gray"
                >
                    Buka Halaman Midtrans
                </x-filament::button>
            @endif
        </div>
    @elseif ($instruction['va_number'] !== '')
        <!-- Virtual Account number block with quick clipboard copy -->
        <div x-data="{ copied: false }" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <x-filament::fieldset :label="$instruction['va_bank'] . ' Virtual Account'">
                <div class="flex items-center justify-between gap-2">
                    <p class="font-mono text-base font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $instruction['va_number'] }}
                    </p>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        icon="heroicon-m-clipboard-document"
                        x-on:click="navigator.clipboard?.writeText(@js($instruction['va_number'])); copied = true; setTimeout(() => copied = false, 2000)"
                    >
                        <span x-show="! copied">Salin</span>
                        <span x-show="copied" x-cloak>Tersalin</span>
                    </x-filament::button>
                </div>
            </x-filament::fieldset>

            <x-filament::fieldset label="Berlaku Hingga">
                <p class="text-sm font-medium tabular-nums text-gray-950 dark:text-white">
                    {{ $instruction['expires_at_label'] }}
                </p>
            </x-filament::fieldset>
        </div>
    @else
        <!-- QRIS image and string instructions -->
        <div class="space-y-3">
            @if ($instruction['qris_url'] !== '')
                <div class="flex justify-center rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                    <img
                        src="{{ $instruction['qris_url'] }}"
                        alt="QRIS {{ $instruction['gateway_reference'] }}"
                        class="h-44 w-44 rounded-lg object-contain"
                    />
                </div>
            @endif

            <x-filament::fieldset label="Kode QRIS">
                <p class="break-all font-mono text-xs text-gray-700 dark:text-gray-300">
                    {{ $instruction['qris_string'] }}
                </p>
                <p class="mt-2 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                    Berlaku hingga: {{ $instruction['expires_at_label'] }}
                </p>
            </x-filament::fieldset>
        </div>
    @endif
</div>

