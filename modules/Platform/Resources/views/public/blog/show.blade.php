<!-- Bilingual SEO Blog detail page with breadcrumbs, sanitized rich typography, share button, related posts, and trial CTA -->
<x-landing.layout :layout="$layout">
    <article class="mx-auto max-w-4xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Breadcrumb trail -->
        <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-2 text-xs font-medium text-zinc-500 dark:text-zinc-400">
            <a href="{{ route('platform.landing') }}" class="hover:text-blue-600 dark:hover:text-blue-400">Home</a>
            <span>/</span>
            <a href="{{ route('platform.blog.index') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.blog') }}</a>
            @if (! empty($page['post']['category_name']))
                <span>/</span>
                <a href="{{ $page['post']['category_url'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ $page['post']['category_name'] }}</a>
            @endif
        </nav>

        <!-- Article title and author metadata -->
        <header class="mt-6">
            @if (! empty($page['post']['category_name']))
                <span class="inline-flex rounded-md bg-blue-50 px-2.5 py-1 text-xs font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                    {{ $page['post']['category_name'] }}
                </span>
            @endif
            <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                {{ $page['post']['title'] }}
            </h1>
            <div class="mt-4 flex flex-wrap items-center justify-between gap-4 border-b border-zinc-200 pb-6 text-xs text-zinc-500 dark:border-white/10 dark:text-zinc-400">
                <div class="flex flex-wrap items-center gap-2">
                    <span>{{ __('landing.blog.written_by') }} <strong class="font-semibold text-zinc-800 dark:text-zinc-200">{{ $page['post']['author_name'] }}</strong></span>
                    <span>&bull;</span>
                    <span>{{ $page['post']['published_date'] }}</span>
                    <span>&bull;</span>
                    <span>{{ $page['post']['reading_time_label'] }}</span>
                </div>

                <!-- Copy share link button -->
                <div x-data="{ copied: false }">
                    <button
                        type="button"
                        @click="navigator.clipboard?.writeText(@js($page['post']['share_url'])); copied = true; setTimeout(() => copied = false, 2000)"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-700 transition hover:bg-zinc-50 dark:border-white/10 dark:bg-[#18181B] dark:text-zinc-200"
                    >
                        <x-filament::icon icon="heroicon-o-link" class="h-3.5 w-3.5" />
                        <span x-show="!copied">{{ __('landing.cta.copy_link') }}</span>
                        <span x-show="copied" x-cloak>{{ __('landing.cta.link_copied') }}</span>
                    </button>
                </div>
            </div>
        </header>

        <!-- Cover image or clean subtle placeholder -->
        @if (! empty($page['post']['cover_url']))
            <figure class="mt-8 overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-white/10 dark:bg-[#18181B]">
                <img
                    src="{{ $page['post']['cover_url'] }}"
                    alt="{{ $page['post']['title'] }}"
                    class="aspect-[16/9] w-full object-cover"
                />
            </figure>
        @endif

        <!-- Sanitized rich editorial content rendered safely -->
        <div class="prose mt-8 max-w-none dark:prose-invert">
            {!! $page['post']['content_html'] !!}
        </div>

        <!-- Inline Free Trial CTA box -->
        <div class="mt-12 rounded-2xl border border-blue-200 bg-blue-50/70 p-6 dark:border-blue-500/30 dark:bg-blue-500/10 sm:p-8">
            <h2 class="text-lg font-bold text-zinc-950 dark:text-white">{{ __('landing.home.closing_title') }}</h2>
            <p class="mt-2 text-sm text-zinc-700 dark:text-zinc-300">{{ __('landing.home.closing_subtitle') }}</p>
            <div class="mt-5 flex flex-wrap gap-3">
                <a href="/app/register" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700">
                    <span>{{ __('landing.cta.start_free_trial') }}</span>
                    <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                </a>
                <a href="{{ route('platform.blog.index') }}" class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-4 py-2.5 text-sm font-semibold text-zinc-800 dark:border-white/15 dark:bg-[#18181B] dark:text-zinc-100">
                    {{ __('landing.cta.back_to_blog') }}
                </a>
            </div>
        </div>
    </article>

    <!-- Related published articles section -->
    @if (count($page['relatedPosts']) > 0)
        <section class="border-t border-zinc-200 bg-white py-14 dark:border-white/10 dark:bg-[#18181B]">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <h2 class="text-xl font-bold tracking-tight text-zinc-950 dark:text-white">
                    {{ __('landing.blog.related_title') }}
                </h2>
                <div class="mt-6 grid grid-cols-1 gap-6 md:grid-cols-3">
                    @foreach ($page['relatedPosts'] as $related)
                        <article class="rounded-xl border border-zinc-200 bg-zinc-50/60 p-5 transition hover:border-blue-300 dark:border-white/10 dark:bg-[#09090B]/60">
                            <span class="rounded-md bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                                {{ $related['category_name'] }}
                            </span>
                            <h3 class="mt-3 text-base font-bold text-zinc-950 dark:text-white">
                                <a href="{{ $related['url'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">
                                    {{ $related['title'] }}
                                </a>
                            </h3>
                            <p class="mt-2 line-clamp-2 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                                {{ $related['excerpt'] }}
                            </p>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>
    @endif
</x-landing.layout>

