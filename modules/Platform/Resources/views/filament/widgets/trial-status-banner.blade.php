<x-filament-widgets::widget>
    <!-- Real-time tenant free trial status banner built strictly with native Filament 5 Blade components -->
    @if ($shouldRender)
        <!-- Native Filament section adapting cleanly to Light and Dark Mode -->
        <x-filament::section :icon="$icon">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <!-- Trial status badge, headline, and explanatory copy -->
                <div class="space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::badge :color="$badgeColor">
                            {{ $badgeText }}
                        </x-filament::badge>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                            {{ $title }}
                        </h3>
                    </div>

                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        {{ $description }}
                    </p>
                </div>

                <!-- Billing upgrade CTA restricted exclusively to roles holding ManageCompanySettings -->
                @if ($canManageBilling && $upgradeUrl !== null)
                    <div class="shrink-0">
                        <x-filament::button
                            tag="a"
                            :href="$upgradeUrl"
                            :color="$ctaColor"
                            icon="heroicon-m-arrow-up-circle"
                        >
                            {{ $ctaLabel }}
                        </x-filament::button>
                    </div>
                @endif
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>

