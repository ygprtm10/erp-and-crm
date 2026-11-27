<!-- Tenant public website settings page built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Direct public URL cards for storefront catalog and laundry tracking -->
    <x-filament::section
        heading="Tautan Halaman Publik Tenant"
        description="Bagikan URL berikut kepada pelanggan untuk mengakses profil usaha, katalog online, dan pelacakan nota."
    >
        <x-slot name="afterHeader">
            @if ($this->publicUrls['is_published'])
                <x-filament::badge color="success">Website Terbit</x-filament::badge>
            @else
                <x-filament::badge color="warning">Masih Draf</x-filament::badge>
            @endif
        </x-slot>

        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            <!-- Public storefront URL card -->
            <x-filament::fieldset label="Storefront &amp; Katalog Publik">
                <div class="flex flex-col gap-3 pt-1 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="font-mono text-sm font-semibold text-gray-950 dark:text-white">
                            {{ $this->publicUrls['storefront_path'] }}
                        </p>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                            {{ $this->publicUrls['storefront_url'] }}
                        </p>
                    </div>

                    <x-filament::button
                        tag="a"
                        :href="$this->publicUrls['storefront_url']"
                        target="_blank"
                        rel="noopener noreferrer"
                        size="sm"
                        color="gray"
                        icon="heroicon-m-arrow-top-right-on-square"
                    >
                        Buka Storefront
                    </x-filament::button>
                </div>
            </x-filament::fieldset>

            <!-- Public laundry / order tracking URL card -->
            <x-filament::fieldset label="Halaman Lacak Status Laundry">
                <div class="flex flex-col gap-3 pt-1 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="font-mono text-sm font-semibold text-gray-950 dark:text-white">
                            {{ $this->publicUrls['tracker_path'] }}
                        </p>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                            {{ $this->publicUrls['tracker_url'] }}
                        </p>
                    </div>

                    <div class="flex items-center gap-2">
                        @if (! $this->publicUrls['has_laundry_module'])
                            <x-filament::badge color="gray">Modul Laundry Nonaktif</x-filament::badge>
                        @endif

                        <x-filament::button
                            tag="a"
                            :href="$this->publicUrls['tracker_url']"
                            target="_blank"
                            rel="noopener noreferrer"
                            size="sm"
                            color="gray"
                            icon="heroicon-m-magnifying-glass"
                        >
                            Buka Tracker
                        </x-filament::button>
                    </div>
                </div>
            </x-filament::fieldset>
        </div>
    </x-filament::section>

    <!-- Native Filament form schema for web_sites configuration -->
    <form id="website-settings-form" wire:submit="save">
        {{ $this->form }}
    </form>
</x-filament-panels::page>

