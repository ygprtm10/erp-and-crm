<!-- Bilingual Help Center home page with search bar, topic category grid, popular guides, and WhatsApp support CTA -->
<x-landing.layout :layout="$layout">
    <!-- Help Center hero with guide search bar -->
    <section class="border-b border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-4xl px-4 text-center sm:px-6 lg:px-8">
            <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                {{ __('landing.help.eyebrow') }}
            </p>
            <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                {{ __('landing.help.title') }}
            </h1>
            <p class="mt-3 text-base text-zinc-600 dark:text-zinc-400">
                {{ __('landing.help.subtitle') }}
            </p>

            <!-- Guide search input -->
            <form action="{{ route('platform.help.index') }}" method="GET" class="mx-auto mt-8 flex max-w-2xl flex-col gap-3 sm:flex-row">
                <input
                    type="search"
                    name="q"
                    value="{{ $page['searchQuery'] }}"
                    placeholder="{{ __('landing.help.search_placeholder') }}"
                    class="flex-1 rounded-xl border border-zinc-300 bg-white px-4 py-3 text-sm text-zinc-900 placeholder-zinc-400 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 dark:border-white/15 dark:bg-[#09090B] dark:text-white"
                />
                <button
                    type="submit"
                    class="inline-flex items-center justify-center rounded-xl bg-blue-600 px-6 py-3 text-sm font-semibold text-white transition hover:bg-blue-700"
                >
                    {{ __('landing.help.search_button') }}
                </button>
            </form>
        </div>
    </section>

    <section class="mx-auto max-w-7xl px-4 py-14 sm:px-6 lg:px-8">
        <!-- Search results panel when ?q=... is active -->
        @if ($page['searchQuery'] !== '')
            <div class="mb-14">
                <h2 class="text-lg font-bold text-zinc-950 dark:text-white">
                    {{ __('landing.help.search_results_title') }} &ldquo;{{ $page['searchQuery'] }}&rdquo;
                </h2>

                @if (count($page['searchResults']) === 0)
                    <p class="mt-4 rounded-xl border border-dashed border-zinc-300 bg-white p-6 text-sm text-zinc-600 dark:border-white/15 dark:bg-[#18181B] dark:text-zinc-400">
                        {{ __('landing.help.empty_search') }}
                    </p>
                @else
                    <div class="mt-5 divide-y divide-zinc-200 rounded-2xl border border-zinc-200 bg-white dark:divide-white/10 dark:border-white/10 dark:bg-[#18181B]">
                        @foreach ($page['searchResults'] as $result)
                            <a href="{{ $result['url'] }}" class="block p-5 transition hover:bg-zinc-50 dark:hover:bg-white/5">
                                <span class="text-xs font-semibold text-blue-600 dark:text-blue-400">{{ $result['category_name'] }}</span>
                                <h3 class="mt-1 text-base font-bold text-zinc-950 dark:text-white">{{ $result['title'] }}</h3>
                                @if (! empty($result['summary']))
                                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $result['summary'] }}</p>
                                @endif
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif

        <!-- Help Center topic categories grid -->
        <div>
            <h2 class="text-xl font-bold tracking-tight text-zinc-950 dark:text-white">
                {{ __('landing.help.categories_title') }}
            </h2>

            <div class="mt-6 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($page['categories'] as $category)
                    <a
                        href="{{ $category['url'] }}"
                        class="flex flex-col justify-between rounded-xl border border-zinc-200 bg-white p-6 transition hover:border-blue-300 hover:shadow-xs dark:border-white/10 dark:bg-[#18181B] dark:hover:border-blue-500/40"
                    >
                        <div>
                            <div class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400">
                                <x-filament::icon :icon="$category['icon']" class="h-5 w-5" />
                            </div>
                            <h3 class="mt-4 text-base font-bold text-zinc-950 dark:text-white">
                                {{ $category['name'] }}
                            </h3>
                            @if (! empty($category['description']))
                                <p class="mt-1.5 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                                    {{ $category['description'] }}
                                </p>
                            @endif
                        </div>

                        <p class="mt-5 text-xs font-semibold text-blue-600 dark:text-blue-400">
                            {{ $category['articles_count_label'] }} &rarr;
                        </p>
                    </a>
                @endforeach
            </div>
        </div>

        <!-- Popular Help Center guides list (shown when no search query is active) -->
        @if ($page['searchQuery'] === '' && count($page['popularArticles']) > 0)
            <div class="mt-16">
                <h2 class="text-xl font-bold tracking-tight text-zinc-950 dark:text-white">
                    {{ __('landing.help.popular_title') }}
                </h2>

                <div class="mt-6 grid grid-cols-1 gap-4 md:grid-cols-2">
                    @foreach ($page['popularArticles'] as $article)
                        <a
                            href="{{ $article['url'] }}"
                            class="flex items-start justify-between gap-4 rounded-xl border border-zinc-200 bg-white p-5 transition hover:border-blue-300 dark:border-white/10 dark:bg-[#18181B] dark:hover:border-blue-500/40"
                        >
                            <div>
                                <span class="text-[11px] font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                                    {{ $article['category_name'] }}
                                </span>
                                <h3 class="mt-1 text-sm font-bold text-zinc-950 dark:text-white sm:text-base">
                                    {{ $article['title'] }}
                                </h3>
                                @if (! empty($article['summary']))
                                    <p class="mt-1 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                                        {{ $article['summary'] }}
                                    </p>
                                @endif
                            </div>
                            <x-filament::icon icon="heroicon-m-chevron-right" class="mt-1 h-5 w-5 shrink-0 text-zinc-400" />
                        </a>
                    @endforeach
                </div>
            </div>
        @endif

        <!-- Direct WhatsApp Support CTA sourced from CMS Settings -->
        <div class="mt-16 rounded-2xl border border-zinc-200 bg-white p-8 dark:border-white/10 dark:bg-[#18181B]">
            <div class="flex flex-col items-start justify-between gap-6 md:flex-row md:items-center">
                <div>
                    <h2 class="text-lg font-bold text-zinc-950 dark:text-white">
                        {{ __('landing.help.need_more_help_title') }}
                    </h2>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                        {{ __('landing.help.need_more_help_subtitle') }}
                    </p>
                </div>
                @if (! empty($layout['contact']['whatsapp_url']))
                    <a
                        href="{{ $layout['contact']['whatsapp_url'] }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex shrink-0 items-center gap-2 rounded-lg bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-700"
                    >
                        <span>{{ __('landing.cta.contact_whatsapp') }}</span>
                        <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="h-4 w-4" />
                    </a>
                @endif
            </div>
        </div>
    </section>
</x-landing.layout>

