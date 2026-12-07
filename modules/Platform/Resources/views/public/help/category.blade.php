<!-- Help Center category listing page with sidebar category navigation -->
<x-landing.layout :layout="$layout">
    <section class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Breadcrumb -->
        <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-xs font-medium text-zinc-500 dark:text-zinc-400">
            <a href="{{ route('platform.help.index') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.help_center') }}</a>
            <span>/</span>
            <span class="text-zinc-900 dark:text-white">{{ $page['category']['name'] }}</span>
        </nav>

        <div class="mt-8 grid grid-cols-1 gap-8 lg:grid-cols-12">
            <!-- Sidebar category switcher -->
            <aside class="lg:col-span-3">
                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-white/10 dark:bg-[#18181B]">
                    <p class="px-2.5 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                        {{ __('landing.help.other_categories') }}
                    </p>
                    <ul class="mt-3 space-y-1">
                        @foreach ($page['sidebarCategories'] as $item)
                            <li>
                                <a
                                    href="{{ $item['url'] }}"
                                    class="block rounded-lg px-3 py-2 text-sm font-medium transition {{ $item['is_active'] ? 'bg-blue-50 font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300' : 'text-zinc-700 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-white/5' }}"
                                >
                                    {{ $item['name'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </aside>

            <!-- Category guide list -->
            <div class="lg:col-span-9">
                <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-[#18181B] sm:p-8">
                    <h1 class="text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                        {{ $page['category']['name'] }}
                    </h1>
                    @if (! empty($page['category']['description']))
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                            {{ $page['category']['description'] }}
                        </p>
                    @endif

                    <div class="mt-8 divide-y divide-zinc-200 border-t border-zinc-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($page['articles'] as $article)
                            <a
                                href="{{ $article['url'] }}"
                                class="flex items-start justify-between gap-4 py-5 transition hover:text-blue-600 dark:hover:text-blue-400"
                            >
                                <div>
                                    <h2 class="text-base font-bold text-zinc-950 dark:text-white">
                                        {{ $article['title'] }}
                                    </h2>
                                    @if (! empty($article['summary']))
                                        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                                            {{ $article['summary'] }}
                                        </p>
                                    @endif
                                </div>
                                <x-filament::icon icon="heroicon-m-chevron-right" class="mt-1 h-5 w-5 shrink-0 text-zinc-400" />
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </section>
</x-landing.layout>

