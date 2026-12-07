<!-- Super Admin Platform Midtrans settings page built strictly with native Filament 5 Blade components (Zero PHP in Blade) -->
<x-filament-panels::page>
    <div class="space-y-6">
        <!-- Gateway readiness diagnostic banner showing live Sandbox/Production status or exact missing configuration items -->
        @if ($this->readinessDiagnostics['is_ready'])
            <div class="rounded-2xl border border-success-200 bg-success-50/80 p-4 dark:border-success-500/30 dark:bg-success-500/10">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex items-start gap-3">
                        <x-filament::icon
                            icon="heroicon-m-check-circle"
                            class="mt-0.5 h-5 w-5 shrink-0 text-success-600 dark:text-success-400"
                        />
                        <div class="space-y-1">
                            <p class="text-sm font-bold text-success-900 dark:text-success-200">
                                Midtrans Platform Siap Digunakan (Mode {{ $this->readinessDiagnostics['mode_label'] }})
                            </p>
                            <p class="text-xs text-success-800 dark:text-success-300">
                                Checkout langganan paket &amp; modul tenant aktif dengan
                                <span class="font-semibold tabular-nums">{{ $this->readinessDiagnostics['enabled_channels_count'] }}</span>
                                metode pembayaran Direct-to-Channel.
                            </p>
                        </div>
                    </div>

                    <x-filament::badge color="success">
                        Siap Digunakan
                    </x-filament::badge>
                </div>
            </div>
        @else
            <div class="rounded-2xl border border-warning-200 bg-warning-50/80 p-4 dark:border-warning-500/30 dark:bg-warning-500/10">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex items-start gap-3">
                        <x-filament::icon
                            icon="heroicon-m-exclamation-triangle"
                            class="mt-0.5 h-5 w-5 shrink-0 text-warning-600 dark:text-warning-400"
                        />
                        <div class="space-y-1.5">
                            <p class="text-sm font-bold text-warning-900 dark:text-warning-200">
                                Midtrans Platform Belum Siap Digunakan (Mode {{ $this->readinessDiagnostics['mode_label'] }})
                            </p>
                            <ul class="list-disc space-y-0.5 pl-4 text-xs text-warning-800 dark:text-warning-300">
                                @foreach ($this->readinessDiagnostics['issues'] as $issue)
                                    <li>{{ $issue }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>

                    <x-filament::badge color="warning">
                        Perlu Konfigurasi
                    </x-filament::badge>
                </div>
            </div>
        @endif

        <!-- Settings form submitted to PlatformPaymentSettingsPage::save() -->
        <form wire:submit="save" class="space-y-6">
            <!-- Rendered Filament 5 schema sections -->
            {{ $this->form }}

            <!-- Read-only copyable SaaS subscription webhook URL card -->
            <x-filament::section
                heading="Salin Cepat URL Webhook Langganan SaaS"
                description="Endpoint ini khusus menerima callback pembayaran langganan SaaS (SUB-...) pada akun Midtrans Pemilik Platform."
                icon="heroicon-o-link"
            >
                <div
                    x-data="{ copied: false }"
                    class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold uppercase tracking-wider text-gray-600 dark:text-gray-300">
                            Webhook Langganan SaaS (SUB-...)
                        </span>
                        <x-filament::badge color="primary">POST</x-filament::badge>
                    </div>

                    <p class="mt-2 break-all font-mono text-xs text-gray-900 dark:text-gray-100">
                        {{ $saasWebhookUrl }}
                    </p>

                    <div class="mt-3 flex justify-end">
                        <x-filament::button
                            type="button"
                            size="xs"
                            color="gray"
                            icon="heroicon-m-clipboard-document"
                            x-on:click="navigator.clipboard?.writeText(@js($saasWebhookUrl)); copied = true; setTimeout(() => copied = false, 2000)"
                        >
                            <span x-show="! copied">Salin URL</span>
                            <span x-show="copied" x-cloak>Tersalin</span>
                        </x-filament::button>
                    </div>
                </div>
            </x-filament::section>

            <!-- Primary form submit action aligned to bottom right -->
            <div class="flex items-center justify-end gap-3">
                <x-filament::button
                    type="submit"
                    icon="heroicon-m-check"
                    color="primary"
                >
                    Simpan Pengaturan
                </x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>
