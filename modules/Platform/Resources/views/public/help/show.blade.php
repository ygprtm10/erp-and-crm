<!-- Help Center tutorial detail page with sidebar navigation, sanitized rich body, and interactive helpfulness feedback widget -->
<x-landing.layout :layout="$layout">
    <section class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Breadcrumb -->
        <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-2 text-xs font-medium text-zinc-500 dark:text-zinc-400">
            <a href="{{ route('platform.help.index') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.help_center') }}</a>
            <span>/</span>
            <a href="{{ $page['category']['url'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ $page['category']['name'] }}</a>
            <span>/</span>
            <span class="text-zinc-900 dark:text-white">{{ $page['article']['title'] }}</span>
        </nav>

        <div class="mt-8 grid grid-cols-1 gap-8 lg:grid-cols-12">
            <!-- Left sidebar: sibling guides and other categories -->
            <aside class="space-y-6 lg:col-span-3">
                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-white/10 dark:bg-[#18181B]">
                    <p class="px-2.5 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                        {{ __('landing.help.articles_in_category') }}
                    </p>
                    <ul class="mt-3 space-y-1">
                        @foreach ($page['siblingArticles'] as $sibling)
                            <li>
                                <a
                                    href="{{ $sibling['url'] }}"
                                    class="block rounded-lg px-3 py-2 text-xs font-medium leading-snug transition {{ $sibling['is_active'] ? 'bg-blue-50 font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300' : 'text-zinc-700 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-white/5' }}"
                                >
                                    {{ $sibling['title'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>

                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-white/10 dark:bg-[#18181B]">
                    <p class="px-2.5 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                        {{ __('landing.help.other_categories') }}
                    </p>
                    <ul class="mt-3 space-y-1">
                        @foreach ($page['sidebarCategories'] as $item)
                            <li>
                                <a
                                    href="{{ $item['url'] }}"
                                    class="block rounded-lg px-3 py-2 text-xs font-medium transition {{ $item['is_active'] ? 'font-semibold text-blue-600 dark:text-blue-400' : 'text-zinc-600 hover:bg-zinc-50 dark:text-zinc-400 dark:hover:bg-white/5' }}"
                                >
                                    {{ $item['name'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </aside>

            <!-- Main tutorial article content -->
            <article class="lg:col-span-9">
                <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-[#18181B] sm:p-10">
                    <span class="inline-flex rounded-md bg-blue-50 px-2.5 py-1 text-xs font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                        {{ $page['category']['name'] }}
                    </span>

                    <h1 class="mt-3 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                        {{ $page['article']['title'] }}
                    </h1>

                    @if (! empty($page['article']['summary']))
                        <p class="mt-3 text-base text-zinc-600 dark:text-zinc-400">
                            {{ $page['article']['summary'] }}
                        </p>
                    @endif

                    @if (! empty($page['article']['cover_url']))
                        <figure class="mt-6 overflow-hidden rounded-xl border border-zinc-200 dark:border-white/10">
                            <img src="{{ $page['article']['cover_url'] }}" alt="{{ $page['article']['title'] }}" class="w-full object-cover" />
                        </figure>
                    @endif

                    <!-- Sanitized tutorial rich HTML content -->
                    <div class="prose mt-8 max-w-none border-t border-zinc-200 pt-8 dark:border-white/10 dark:prose-invert">
                        {!! $page['article']['content_html'] !!}
                    </div>

                    <!-- Interactive helpfulness feedback widget backed by rate-limited, session-deduplicated POST endpoint -->
                    <div class="mt-10 rounded-xl border border-zinc-200 bg-zinc-50 p-6 dark:border-white/10 dark:bg-[#09090B]">
                        <p class="text-sm font-semibold text-zinc-950 dark:text-white">
                            {{ __('landing.help.helpful_question') }}
                        </p>

                        @if (! empty($page['article']['voted_choice']))
                            <p class="mt-2 text-sm text-emerald-700 dark:text-emerald-400">
                                {{ __('landing.help.helpful_thanks') }}
                            </p>
                        @else
                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <form action="{{ $page['article']['feedback_url'] }}" method="POST">
                                    @csrf
                                    <input type="hidden" name="helpful" value="yes" />
                                    <button
                                        type="submit"
                                        class="inline-flex items-center gap-2 rounded-lg border border-zinc-300 bg-white px-4 py-2 text-sm font-semibold text-zinc-800 transition hover:border-blue-500 hover:text-blue-600 dark:border-white/15 dark:bg-[#18181B] dark:text-zinc-100"
                                    >
                                        <x-filament::icon icon="heroicon-o-hand-thumb-up" class="h-4 w-4" />
                                        <span>{{ __('landing.help.helpful_yes') }}</span>
                                    </button>
                                </form>

                                <form action="{{ $page['article']['feedback_url'] }}" method="POST">
                                    @csrf
                                    <input type="hidden" name="helpful" value="no" />
                                    <button
                                        type="submit"
                                        class="inline-flex items-center gap-2 rounded-lg border border-zinc-300 bg-white px-4 py-2 text-sm font-semibold text-zinc-800 transition hover:border-zinc-400 dark:border-white/15 dark:bg-[#18181B] dark:text-zinc-100"
                                    >
                                        <x-filament::icon icon="heroicon-o-hand-thumb-down" class="h-4 w-4" />
                                        <span>{{ __('landing.help.helpful_no') }}</span>
                                    </button>
                                </form>
                            </div>
                        @endif
                    </div>
                </div>
            </article>
        </div>
    </section>
</x-landing.layout>

