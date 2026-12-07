<!-- Bilingual SEO Blog index with search bar, category filter pills, featured card, grid, and pagination -->
<x-landing.layout :layout="$layout">
    <!-- Blog hero with search input and category filter pills -->
    <section class="border-b border-zinc-200 bg-white py-14 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                    {{ __('landing.blog.eyebrow') }}
                </p>
                <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                    {{ __('landing.blog.title') }}
                </h1>
                <p class="mt-3 text-base text-zinc-600 dark:text-zinc-400">
                    {{ __('landing.blog.subtitle') }}
                </p>
            </div>

            <!-- Blog search form preserving active category when present -->
            <form action="{{ route('platform.blog.index') }}" method="GET" class="mt-7 flex max-w-2xl flex-col gap-3 sm:flex-row">
                @if ($page['activeCategory'] !== '')
                    <input type="hidden" name="kategori" value="{{ $page['activeCategory'] }}" />
                @endif
                <div class="relative flex-1">
                    <input
                        type="search"
                        name="q"
                        value="{{ $page['searchQuery'] }}"
                        placeholder="{{ __('landing.blog.search_placeholder') }}"
                        class="w-full rounded-xl border border-zinc-300 bg-white px-4 py-2.5 text-sm text-zinc-900 placeholder-zinc-400 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 dark:border-white/15 dark:bg-[#09090B] dark:text-white"
                    />
                </div>
                <button
                    type="submit"
                    class="inline-flex items-center justify-center rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-blue-700"
                >
                    {{ __('landing.blog.search_button') }}
                </button>
            </form>

            <!-- Category filter pills -->
            <div class="mt-6 flex flex-wrap gap-2">
                <a
                    href="{{ route('platform.blog.index') }}"
                    class="rounded-full border px-3.5 py-1.5 text-xs font-semibold transition {{ $page['activeCategory'] === '' ? 'border-blue-600 bg-blue-600 text-white' : 'border-zinc-200 bg-zinc-50 text-zinc-700 hover:border-blue-300 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300' }}"
                >
                    {{ __('landing.blog.all_categories') }}
                </a>
                @foreach ($page['categories'] as $category)
                    <a
                        href="{{ $category['url'] }}"
                        class="rounded-full border px-3.5 py-1.5 text-xs font-semibold transition {{ $category['is_active'] ? 'border-blue-600 bg-blue-600 text-white' : 'border-zinc-200 bg-zinc-50 text-zinc-700 hover:border-blue-300 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300' }}"
                    >
                        {{ $category['name'] }}
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <section class="mx-auto max-w-7xl px-4 py-14 sm:px-6 lg:px-8">
        <!-- Featured blog article highlight card -->
        @if (! empty($page['featuredPost']))
            <article class="mb-12 grid grid-cols-1 overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-2xs dark:border-white/10 dark:bg-[#18181B] lg:grid-cols-12">
                <div class="lg:col-span-6">
                    @if (! empty($page['featuredPost']['cover_url']))
                        <img
                            src="{{ $page['featuredPost']['cover_url'] }}"
                            alt="{{ $page['featuredPost']['title'] }}"
                            class="h-full min-h-[260px] w-full object-cover"
                        />
                    @else
                        <div class="flex h-full min-h-[260px] flex-col items-center justify-center border-b border-dashed border-zinc-300 bg-zinc-100/70 p-6 text-center text-zinc-500 dark:border-white/15 dark:bg-zinc-800/40 dark:text-zinc-400 lg:border-b-0 lg:border-r">
                            <x-filament::icon icon="heroicon-o-photo" class="h-8 w-8" />
                            <p class="mt-2 text-xs font-medium">{{ __('landing.blog.featured_badge') }}</p>
                        </div>
                    @endif
                </div>
                <div class="flex flex-col justify-between p-6 sm:p-8 lg:col-span-6">
                    <div>
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="rounded-md bg-blue-600 px-2.5 py-0.5 font-semibold text-white">
                                {{ __('landing.blog.featured_badge') }}
                            </span>
                            <span class="rounded-md bg-blue-50 px-2.5 py-0.5 font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                                {{ $page['featuredPost']['category_name'] }}
                            </span>
                            <span class="text-zinc-500 dark:text-zinc-400">{{ $page['featuredPost']['reading_time_label'] }}</span>
                        </div>
                        <h2 class="mt-4 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white">
                            <a href="{{ $page['featuredPost']['url'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">
                                {{ $page['featuredPost']['title'] }}
                            </a>
                        </h2>
                        <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                            {{ $page['featuredPost']['excerpt'] }}
                        </p>
                    </div>
                    <div class="mt-6 flex items-center justify-between border-t border-zinc-100 pt-4 text-xs text-zinc-500 dark:border-white/10 dark:text-zinc-400">
                        <span>{{ $page['featuredPost']['author_name'] }} &bull; {{ $page['featuredPost']['published_date'] }}</span>
                        <a href="{{ $page['featuredPost']['url'] }}" class="inline-flex items-center gap-1 font-semibold text-blue-600 hover:underline dark:text-blue-400">
                            <span>{{ __('landing.cta.read_more') }}</span>
                            <x-filament::icon icon="heroicon-m-arrow-right" class="h-3.5 w-3.5" />
                        </a>
                    </div>
                </div>
            </article>
        @endif

        <!-- Paginated articles grid -->
        @if (count($page['posts']) === 0 && empty($page['featuredPost']))
            <div class="rounded-2xl border border-dashed border-zinc-300 bg-white p-12 text-center dark:border-white/15 dark:bg-[#18181B]">
                <p class="text-base font-semibold text-zinc-900 dark:text-white">{{ __('landing.blog.empty_title') }}</p>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ __('landing.blog.empty_subtitle') }}</p>
            </div>
        @else
            <div class="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
                @foreach ($page['posts'] as $post)
                    <article class="flex flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white transition hover:border-blue-300 dark:border-white/10 dark:bg-[#18181B] dark:hover:border-blue-500/40">
                        @if (! empty($post['cover_url']))
                            <img src="{{ $post['cover_url'] }}" alt="{{ $post['title'] }}" loading="lazy" class="aspect-[16/9] w-full object-cover" />
                        @else
                            <div class="flex aspect-[16/9] items-center justify-center border-b border-dashed border-zinc-300 bg-zinc-100/70 text-zinc-400 dark:border-white/15 dark:bg-zinc-800/40">
                                <x-filament::icon icon="heroicon-o-photo" class="h-7 w-7" />
                            </div>
                        @endif

                        <div class="flex flex-1 flex-col justify-between p-5">
                            <div>
                                <div class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                                    <span class="rounded-md bg-blue-50 px-2 py-0.5 font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                                        {{ $post['category_name'] }}
                                    </span>
                                    <span>{{ $post['reading_time_label'] }}</span>
                                </div>
                                <h3 class="mt-3 text-base font-bold leading-snug text-zinc-950 dark:text-white">
                                    <a href="{{ $post['url'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">
                                        {{ $post['title'] }}
                                    </a>
                                </h3>
                                <p class="mt-2 line-clamp-3 text-sm text-zinc-600 dark:text-zinc-400">
                                    {{ $post['excerpt'] }}
                                </p>
                            </div>
                            <div class="mt-5 flex items-center justify-between border-t border-zinc-100 pt-3.5 text-xs text-zinc-500 dark:border-white/10 dark:text-zinc-400">
                                <span>{{ $post['published_date'] }}</span>
                                <a href="{{ $post['url'] }}" class="font-semibold text-blue-600 hover:underline dark:text-blue-400">
                                    {{ __('landing.cta.read_more') }}
                                </a>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>

            <!-- Laravel pagination links -->
            @if (! empty($page['paginator']) && $page['paginator']->hasPages())
                <div class="mt-10">
                    {{ $page['paginator']->links() }}
                </div>
            @endif
        @endif
    </section>
</x-landing.layout>

