<!-- Single industry solution deep-dive page with challenges, workflow steps, and CMS media slot -->
<x-landing.layout :layout="$layout">
    <!-- Hero header for the selected industry solution -->
    <section class="border-b border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 items-center gap-10 lg:grid-cols-12">
                <div class="lg:col-span-6">
                    <span class="inline-flex rounded-full border border-blue-200 bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/15 dark:text-blue-300">
                        {{ $page['solution']['badge'] }}
                    </span>
                    <h1 class="mt-4 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                        {{ $page['solution']['title'] }}
                    </h1>
                    <p class="mt-4 text-base leading-relaxed text-zinc-600 dark:text-zinc-400">
                        {{ $page['solution']['summary'] }}
                    </p>
                    <div class="mt-7 flex flex-wrap gap-3">
                        <a href="/app/register" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-700">
                            <span>{{ __('landing.cta.start_free_trial') }}</span>
                            <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                        </a>
                        <a href="{{ route('platform.pricing') }}" class="inline-flex items-center rounded-lg border border-zinc-300 px-5 py-2.5 text-sm font-semibold text-zinc-800 dark:border-white/15 dark:text-zinc-100">
                            {{ __('landing.cta.view_pricing') }}
                        </a>
                    </div>
                </div>

                <div class="lg:col-span-6">
                    <x-landing.media-slot :slot="$page['solution']['media']" />
                </div>
            </div>
        </div>
    </section>

    <!-- Challenges vs Platform workflow breakdown -->
    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 gap-8 md:grid-cols-2">
            <!-- Operational challenges card -->
            <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-[#18181B]">
                <h2 class="text-lg font-bold text-zinc-950 dark:text-white">
                    {{ __('landing.solutions.challenges_title') }}
                </h2>
                <ul class="mt-5 space-y-3 text-sm text-zinc-700 dark:text-zinc-300">
                    @foreach ($page['solution']['challenges'] as $challenge)
                        <li class="flex items-start gap-2.5">
                            <x-filament::icon icon="heroicon-m-exclamation-circle" class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
                            <span>{{ $challenge }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>

            <!-- How the platform resolves them -->
            <div class="rounded-2xl border border-blue-200 bg-white p-6 dark:border-blue-500/30 dark:bg-[#18181B]">
                <h2 class="text-lg font-bold text-zinc-950 dark:text-white">
                    {{ __('landing.solutions.workflow_title') }}
                </h2>
                <ul class="mt-5 space-y-3 text-sm text-zinc-700 dark:text-zinc-300">
                    @foreach ($page['solution']['workflows'] as $workflow)
                        <li class="flex items-start gap-2.5">
                            <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
                            <span>{{ $workflow }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>

        <!-- Recommended modules strip -->
        <div class="mt-10 rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-[#18181B]">
            <h3 class="text-sm font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                {{ __('landing.solutions.recommended_modules') }}
            </h3>
            <div class="mt-4 flex flex-wrap gap-2">
                @foreach ($page['solution']['modules'] as $moduleName)
                    <span class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/15 dark:text-blue-300">
                        {{ $moduleName }}
                    </span>
                @endforeach
            </div>
        </div>

        <!-- Links to other industry solutions -->
        <div class="mt-14">
            <h3 class="text-lg font-bold text-zinc-950 dark:text-white">
                {{ __('landing.solutions.other_solutions') }}
            </h3>
            <div class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
                @foreach ($page['otherSolutions'] as $other)
                    <a
                        href="{{ $other['url'] }}"
                        class="rounded-xl border border-zinc-200 bg-white p-5 transition hover:border-blue-300 dark:border-white/10 dark:bg-[#18181B] dark:hover:border-blue-500/40"
                    >
                        <p class="text-xs font-semibold text-blue-600 dark:text-blue-400">{{ $other['badge'] }}</p>
                        <p class="mt-1.5 text-sm font-bold text-zinc-950 dark:text-white">{{ $other['title'] }}</p>
                    </a>
                @endforeach
            </div>
        </div>
    </section>
</x-landing.layout>

