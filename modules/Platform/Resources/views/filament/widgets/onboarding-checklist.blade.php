<x-filament-widgets::widget>
    <!-- Interactive Owner onboarding checklist built strictly with native Filament 5 Blade components -->
    @if ($shouldRender)
        <!-- Native Filament section containing dynamic progress summary and 4 setup milestones -->
        <x-filament::section
            heading="Panduan Memulai Usaha Anda"
            :description="$progressLabel"
            icon="heroicon-o-rocket-launch"
        >
            <!-- Section header action allowing the Owner to dismiss the onboarding checklist -->
            <x-slot name="headerEnd">
                <x-filament::button
                    type="button"
                    wire:click="dismissOnboarding"
                    color="gray"
                    size="sm"
                    icon="heroicon-m-x-mark"
                >
                    Sembunyikan Panduan
                </x-filament::button>
            </x-slot>

            <!-- Clean progress bar tracking completed milestones -->
            <div class="mb-5 space-y-2">
                <div class="flex items-center justify-between text-xs font-medium text-gray-600 dark:text-gray-300">
                    <span>Progres Persiapan Akun</span>
                    <span class="tabular-nums">{{ $progressLabel }} ({{ $progressPercent }}%)</span>
                </div>
                <div class="h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                    <div
                        class="h-full rounded-full bg-primary-600 transition-all duration-300 dark:bg-primary-500"
                        style="{{ $progressWidthStyle }}"
                    ></div>
                </div>
            </div>

            <!-- 4 live database-backed setup milestone items -->
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                @foreach ($steps as $step)
                    <div class="flex items-start justify-between gap-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <div class="flex items-start gap-3">
                            <x-filament::icon
                                :icon="$step['icon']"
                                class="mt-0.5 h-5 w-5 shrink-0 {{ $step['completed'] ? 'text-success-600 dark:text-success-400' : 'text-gray-400 dark:text-gray-500' }}"
                            />

                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="text-sm font-semibold text-gray-950 dark:text-white">
                                        {{ $step['title'] }}
                                    </p>
                                    <x-filament::badge :color="$step['status_color']" size="sm">
                                        {{ $step['status_label'] }}
                                    </x-filament::badge>
                                </div>
                                <p class="text-xs leading-relaxed text-gray-600 dark:text-gray-400">
                                    {{ $step['description'] }}
                                </p>
                            </div>
                        </div>

                        <div class="shrink-0">
                            <x-filament::button
                                tag="a"
                                :href="$step['url']"
                                :color="$step['completed'] ? 'gray' : 'primary'"
                                size="xs"
                            >
                                {{ $step['action_label'] }}
                            </x-filament::button>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>

