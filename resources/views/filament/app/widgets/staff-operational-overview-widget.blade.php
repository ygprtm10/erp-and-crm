<!-- Zero-PHP Filament 5 operational welcome widget for Cashier and WarehouseStaff roles without exposing financial figures. -->
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">
            Selamat Datang, {{ $userName }}
        </x-slot>

        <x-slot name="description">
            {{ $companyName }} • {{ $roleDescription }}
        </x-slot>

        <x-slot name="afterHeader">
            <x-filament::badge :color="$roleColor">
                Peran: {{ $roleLabel }}
            </x-filament::badge>
        </x-slot>

        @if (! empty($shortcuts))
            <div class="flex flex-wrap gap-3">
                @foreach ($shortcuts as $shortcut)
                    <x-filament::button
                        tag="a"
                        :href="$shortcut['url']"
                        :color="$shortcut['color']"
                        :icon="$shortcut['icon']"
                    >
                        {{ $shortcut['label'] }}
                    </x-filament::button>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>

