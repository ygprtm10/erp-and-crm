<!-- Subtle native Filament 5 role indicator badge rendered before the topbar user menu. -->
@if ($roleLabel !== null)
    <div class="hidden items-center sm:flex">
        <x-filament::badge :color="$roleColor" size="sm">
            {{ $roleLabel }}
        </x-filament::badge>
    </div>
@endif

