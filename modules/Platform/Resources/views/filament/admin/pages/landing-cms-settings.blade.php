<!-- Super Admin Website & Social Proof CMS settings page built strictly with native Filament 5 Blade components -->
<x-filament-panels::page>
    <!-- Form container delegating CMS updates to LandingCmsSettingsPage::save() -->
    <form wire:submit="save" class="space-y-6">
        <!-- Rendered Filament 5 tabbed form schema -->
        {{ $this->form }}

        <!-- Submit button aligned cleanly to the bottom right -->
        <div class="flex items-center justify-end gap-3">
            <x-filament::button
                type="submit"
                icon="heroicon-m-check"
                color="primary"
            >
                Simpan Pengaturan Website
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>

