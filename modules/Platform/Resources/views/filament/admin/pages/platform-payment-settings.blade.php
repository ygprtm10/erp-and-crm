<!-- Super Admin Platform Midtrans settings page built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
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
</x-filament-panels::page>
