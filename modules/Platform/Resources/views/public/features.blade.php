<!-- Comprehensive Stage 1-5 features overview page with section anchors and managed CMS media slots -->
<x-landing.layout :layout="$layout">
    <!-- Page header with quick anchor pills -->
    <section class="border-b border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                    {{ __('landing.features.eyebrow') }}
                </p>
                <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                    {{ __('landing.features.title') }}
                </h1>
                <p class="mt-4 text-base leading-relaxed text-zinc-600 dark:text-zinc-400">
                    {{ __('landing.features.subtitle') }}
                </p>
            </div>

            <!-- Section navigation anchors -->
            <div class="mt-8 flex flex-wrap gap-2">
                @foreach ($page['anchors'] as $anchor)
                    <a
                        href="#{{ $anchor['id'] }}"
                        class="rounded-lg border border-zinc-200 bg-zinc-50 px-3.5 py-2 text-xs font-semibold text-zinc-700 transition hover:border-blue-300 hover:text-blue-600 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:text-blue-400"
                    >
                        {{ $anchor['label'] }}
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <!-- Alternating feature detail bands -->
    <div class="divide-y divide-zinc-200 dark:divide-white/10">
        @foreach ($page['sections'] as $section)
            <section id="{{ $section['id'] }}" class="scroll-mt-24 py-16 lg:py-20">
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="grid grid-cols-1 items-center gap-10 lg:grid-cols-12">
                        <div class="lg:col-span-5">
                            <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                                {{ $section['eyebrow'] }}
                            </p>
                            <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white">
                                {{ $section['title'] }}
                            </h2>
                            <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400 sm:text-base">
                                {{ $section['description'] }}
                            </p>

                            <ul class="mt-6 space-y-2.5 text-sm text-zinc-700 dark:text-zinc-300">
                                @foreach ($section['highlights'] as $highlight)
                                    <li class="flex items-start gap-2.5">
                                        <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
                                        <span>{{ $highlight }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <div class="lg:col-span-7">
                            <x-landing.media-slot :slot="$section['media']" />
                        </div>
                    </div>
                </div>
            </section>
        @endforeach
    </div>

    <!-- Bottom trial conversion band -->
    <section class="border-t border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto flex max-w-7xl flex-col items-start justify-between gap-6 px-4 sm:px-6 md:flex-row md:items-center lg:px-8">
            <div>
                <h2 class="text-xl font-bold text-zinc-950 dark:text-white">{{ __('landing.home.closing_title') }}</h2>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ __('landing.home.closing_subtitle') }}</p>
            </div>
            <div class="flex shrink-0 items-center gap-3">
                <a href="/app/register" class="rounded-lg bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-700">
                    {{ __('landing.cta.start_free_trial') }}
                </a>
                <a href="{{ route('platform.pricing') }}" class="rounded-lg border border-zinc-300 px-5 py-2.5 text-sm font-semibold text-zinc-800 dark:border-white/15 dark:text-zinc-100">
                    {{ __('landing.cta.view_pricing') }}
                </a>
            </div>
        </div>
    </section>
</x-landing.layout>

