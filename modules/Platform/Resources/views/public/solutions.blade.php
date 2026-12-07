<!-- Industry solutions directory page highlighting Retail, Rusunawa Multi-Unit, Service, and POS F&B -->
<x-landing.layout :layout="$layout">
    <!-- Solutions header -->
    <section class="border-b border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                    {{ __('landing.solutions.eyebrow') }}
                </p>
                <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                    {{ __('landing.solutions.title') }}
                </h1>
                <p class="mt-4 text-base leading-relaxed text-zinc-600 dark:text-zinc-400">
                    {{ __('landing.solutions.subtitle') }}
                </p>
            </div>
        </div>
    </section>

    <!-- 2-column industry solutions cards grid -->
    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 gap-8 md:grid-cols-2">
            @foreach ($page['solutions'] as $solution)
                <article class="flex flex-col justify-between overflow-hidden rounded-2xl border border-zinc-200 bg-white p-6 shadow-2xs dark:border-white/10 dark:bg-[#18181B]">
                    <div>
                        <x-landing.media-slot :slot="$solution['media']" />

                        <span class="mt-5 inline-flex rounded-md bg-blue-50 px-2.5 py-1 text-xs font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                            {{ $solution['badge'] }}
                        </span>

                        <h2 class="mt-3 text-xl font-bold tracking-tight text-zinc-950 dark:text-white">
                            {{ $solution['title'] }}
                        </h2>

                        <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                            {{ $solution['summary'] }}
                        </p>

                        <div class="mt-4 flex flex-wrap gap-1.5">
                            @foreach ($solution['modules'] as $moduleName)
                                <span class="rounded-md border border-zinc-200 bg-zinc-50 px-2.5 py-1 text-xs font-medium text-zinc-700 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300">
                                    {{ $moduleName }}
                                </span>
                            @endforeach
                        </div>
                    </div>

                    <div class="mt-6 border-t border-zinc-100 pt-4 dark:border-white/10">
                        <a
                            href="{{ $solution['url'] }}"
                            class="inline-flex items-center gap-1.5 text-sm font-semibold text-blue-600 hover:underline dark:text-blue-400"
                        >
                            <span>{{ __('landing.cta.view_solution') }}</span>
                            <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                        </a>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
</x-landing.layout>

