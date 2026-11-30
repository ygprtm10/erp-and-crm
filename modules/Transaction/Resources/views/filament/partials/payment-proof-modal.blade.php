<!-- Native Filament 5 modal partial displaying uploaded customer payment proof image and verification metadata -->
<div class="space-y-4">
    <!-- Top summary grid showing order, method, amount, and verification status -->
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <x-filament::fieldset label="Nomor Pesanan">
            <p class="font-mono text-sm font-semibold text-gray-950 dark:text-white">
                {{ $proof['order_number'] }}
            </p>
        </x-filament::fieldset>

        <x-filament::fieldset label="Nominal Pembayaran">
            <p class="text-base font-bold tabular-nums text-gray-950 dark:text-white">
                {{ $proof['formatted_amount'] }}
            </p>
        </x-filament::fieldset>

        <x-filament::fieldset label="Metode Tujuan">
            <p class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ $proof['method_label'] }}
            </p>
            @if ($proof['method_detail'] !== '')
                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                    {{ $proof['method_detail'] }}
                </p>
            @endif
        </x-filament::fieldset>

        <x-filament::fieldset label="Status Verifikasi">
            <x-filament::badge :color="$proof['status_color']">
                {{ $proof['status_label'] }}
            </x-filament::badge>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                Diunggah: {{ $proof['uploaded_at_label'] }}
            </p>
        </x-filament::fieldset>
    </div>

    <!-- Sender metadata block -->
    <x-filament::fieldset label="Informasi Pengirim">
        <div class="space-y-1 text-sm">
            <p class="text-gray-950 dark:text-white">
                <span class="font-medium text-gray-500 dark:text-gray-400">Nama Pengirim:</span>
                {{ $proof['sender_name'] }}
            </p>
            @if ($proof['sender_note'] !== '')
                <p class="text-gray-700 dark:text-gray-300">
                    <span class="font-medium text-gray-500 dark:text-gray-400">Catatan:</span>
                    {{ $proof['sender_note'] }}
                </p>
            @endif
        </div>
    </x-filament::fieldset>

    @if ($proof['rejection_reason'] !== '')
        <!-- Previous rejection reason callout -->
        <x-filament::section icon="heroicon-o-exclamation-triangle" heading="Alasan Penolakan">
            <p class="text-sm text-danger-600 dark:text-danger-400">
                {{ $proof['rejection_reason'] }}
            </p>
        </x-filament::section>
    @endif

    <!-- Uploaded proof image preview and external open action -->
    <x-filament::section heading="Pratinjau Bukti Pembayaran">
        @if ($proof['proof_url'] !== '')
            <div class="space-y-3">
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-gray-50 p-2 dark:border-white/10 dark:bg-white/5">
                    <img
                        src="{{ $proof['proof_url'] }}"
                        alt="Bukti Pembayaran {{ $proof['order_number'] }}"
                        class="mx-auto max-h-96 rounded-lg object-contain"
                    />
                </div>
                <div class="flex justify-end">
                    <x-filament::button
                        tag="a"
                        :href="$proof['proof_url']"
                        target="_blank"
                        rel="noopener noreferrer"
                        size="xs"
                        color="gray"
                        icon="heroicon-m-arrow-top-right-on-square"
                    >
                        Buka Ukuran Penuh
                    </x-filament::button>
                </div>
            </div>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Belum ada file gambar bukti pembayaran terlampir.
            </p>
        @endif
    </x-filament::section>
</div>

