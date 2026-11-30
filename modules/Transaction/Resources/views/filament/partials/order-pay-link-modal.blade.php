<!-- Native Filament 5 modal partial displaying the copyable public order payment and proof upload URL -->
<div x-data="{ copied: false }" class="space-y-4">
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <x-filament::fieldset label="Nomor Pesanan">
            <p class="font-mono text-sm font-semibold text-gray-950 dark:text-white">
                {{ $orderNumber }}
            </p>
        </x-filament::fieldset>

        <x-filament::fieldset label="Sisa Tagihan">
            <p class="text-base font-bold tabular-nums text-gray-950 dark:text-white">
                {{ $formattedRemaining }}
            </p>
        </x-filament::fieldset>
    </div>

    <!-- Read-only public payment URL box with quick clipboard copy -->
    <x-filament::section
        heading="Tautan Pembayaran Pelanggan"
        description="Bagikan tautan berikut ke pelanggan melalui WhatsApp atau chat untuk melihat rekening bank/QRIS statis, membayar via Midtrans BYOG (jika aktif), serta mengunggah bukti transfer."
        icon="heroicon-o-link"
    >
        <div class="rounded-xl border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-white/5">
            <p class="break-all font-mono text-xs text-gray-900 dark:text-gray-100">
                {{ $payUrl }}
            </p>

            <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
                <x-filament::button
                    type="button"
                    size="xs"
                    color="primary"
                    icon="heroicon-m-clipboard-document"
                    x-on:click="navigator.clipboard?.writeText(@js($payUrl)); copied = true; setTimeout(() => copied = false, 2000)"
                >
                    <span x-show="! copied">Salin Link Bayar</span>
                    <span x-show="copied" x-cloak>Tersalin!</span>
                </x-filament::button>

                <x-filament::button
                    tag="a"
                    :href="$payUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    size="xs"
                    color="gray"
                    icon="heroicon-m-arrow-top-right-on-square"
                >
                    Buka Halaman Bayar
                </x-filament::button>
            </div>
        </div>
    </x-filament::section>
</div>

