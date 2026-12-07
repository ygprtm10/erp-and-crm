<!-- Main Kledo-style public SaaS landing page powered 100% by pre-computed CMS & catalog data -->
<x-landing.layout :layout="$layout">
    <!-- Hero section with CMS copy, 3 key metrics, primary CTAs, and hero_dashboard media slot -->
    <section class="border-b border-zinc-200 bg-white dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8 lg:py-24">
            <div class="grid grid-cols-1 items-center gap-12 lg:grid-cols-12">
                <!-- Hero copy column -->
                <div class="lg:col-span-6">
                    <span class="inline-flex items-center gap-2 rounded-full border border-blue-200 bg-blue-50 px-3.5 py-1 text-xs font-semibold text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300">
                        {{ $page['hero']['badge'] }}
                    </span>

                    <h1 class="mt-5 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-5xl sm:leading-[1.12]">
                        {{ $page['hero']['title'] }}
                    </h1>

                    <p class="mt-5 text-base leading-relaxed text-zinc-600 dark:text-zinc-300 sm:text-lg">
                        {{ $page['hero']['subtitle'] }}
                    </p>

                    <!-- Primary and secondary hero CTAs -->
                    <div class="mt-8 flex flex-wrap items-center gap-3">
                        <a
                            href="/app/register"
                            class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700"
                        >
                            <span>{{ __('landing.cta.start_free_trial') }}</span>
                            <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                        </a>
                        <a
                            href="{{ route('platform.features') }}"
                            class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-5 py-3 text-sm font-semibold text-zinc-800 transition hover:bg-zinc-50 dark:border-white/15 dark:bg-[#18181B] dark:text-zinc-100 dark:hover:bg-white/5"
                        >
                            {{ __('landing.cta.explore_features') }}
                        </a>
                    </div>

                    <!-- 3 CMS-managed highlight metrics -->
                    <dl class="mt-10 grid grid-cols-1 gap-4 border-t border-zinc-200 pt-7 dark:border-white/10 sm:grid-cols-3">
                        @foreach ($page['hero']['metrics'] as $metric)
                            <div>
                                <dt class="text-xl font-bold tracking-tight tabular-nums text-zinc-950 dark:text-white">
                                    {{ $metric['value'] }}
                                </dt>
                                <dd class="mt-1 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                                    {{ $metric['label'] }}
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </div>

                <!-- Hero dashboard showcase media slot -->
                <div class="lg:col-span-6">
                    <x-landing.media-slot :slot="$page['media']['hero_dashboard']" />
                </div>
            </div>
        </div>
    </section>

    <!-- Kledo-style dynamic social proof banner and client logo showcase -->
    @if ($page['socialProof']['enabled'])
        <section
            x-data="landingReveal()"
            :class="revealed ? 'is-revealed' : ''"
            class="landing-reveal border-b border-zinc-200 bg-zinc-50 py-14 dark:border-white/10 dark:bg-[#09090B]"
        >
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="text-center">
                    <p class="text-base font-semibold text-zinc-900 dark:text-white sm:text-xl">
                        <span>{{ $page['socialProof']['prefix'] }}</span>
                        <span class="mx-1 font-bold tabular-nums text-blue-600 dark:text-blue-400">
                            {{ $page['socialProof']['formatted_count'] }}
                        </span>
                        <span>{{ $page['socialProof']['suffix'] }}</span>
                    </p>
                </div>

                <!-- Dynamic client logo strip with clean rounded gray placeholder boxes when logo file is not yet uploaded -->
                <div class="mt-8 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
                    @foreach ($page['clientLogos'] as $logo)
                        <div class="flex min-h-[76px] flex-col items-center justify-center rounded-xl border {{ $logo['has_logo'] ? 'border-zinc-200 bg-white dark:border-white/10 dark:bg-[#18181B]' : 'border-dashed border-zinc-300 bg-zinc-100/70 dark:border-white/15 dark:bg-[#18181B]/80' }} px-4 py-3 text-center">
                            @if ($logo['has_logo'])
                                <img
                                    src="{{ $logo['logo_url'] }}"
                                    alt="{{ $logo['name'] }}"
                                    loading="lazy"
                                    class="max-h-10 w-auto object-contain"
                                />
                            @else
                                <span class="text-xs font-semibold text-zinc-700 dark:text-zinc-200">
                                    {{ $logo['name'] }}
                                </span>
                                @if (! empty($logo['industry']))
                                    <span class="mt-0.5 text-[11px] text-zinc-500 dark:text-zinc-400">
                                        {{ $logo['industry'] }}
                                    </span>
                                @endif
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <!-- 4 core advantages grid with scroll reveal -->
    <section
        x-data="landingReveal()"
        :class="revealed ? 'is-revealed' : ''"
        class="landing-reveal mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8"
    >
        <div class="max-w-2xl">
            <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                {{ __('landing.home.advantages_eyebrow') }}
            </p>
            <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                {{ __('landing.home.advantages_title') }}
            </h2>
            <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400 sm:text-base">
                {{ __('landing.home.advantages_subtitle') }}
            </p>
        </div>

        <div class="mt-10 grid grid-cols-1 gap-5 md:grid-cols-2 lg:grid-cols-4">
            @foreach ($page['advantages'] as $advantage)
                <article class="rounded-xl border border-zinc-200 bg-white p-6 shadow-2xs dark:border-white/10 dark:bg-[#18181B]">
                    <p class="text-xs font-semibold tracking-wider text-blue-600 dark:text-blue-400">
                        {{ $advantage['eyebrow'] }}
                    </p>
                    <h3 class="mt-3 text-base font-semibold text-zinc-950 dark:text-white">
                        {{ $advantage['title'] }}
                    </h3>
                    <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                        {{ $advantage['description'] }}
                    </p>
                </article>
            @endforeach
        </div>
    </section>

    <!-- 4-step easy onboarding workflow paired with workflow_onboarding media slot -->
    <section
        x-data="landingReveal()"
        :class="revealed ? 'is-revealed' : ''"
        class="landing-reveal border-y border-zinc-200 bg-white py-20 dark:border-white/10 dark:bg-[#18181B]"
    >
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 items-center gap-12 lg:grid-cols-12">
                <div class="lg:col-span-6">
                    <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                        {{ __('landing.home.steps_eyebrow') }}
                    </p>
                    <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                        {{ __('landing.home.steps_title') }}
                    </h2>
                    <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400 sm:text-base">
                        {{ __('landing.home.steps_subtitle') }}
                    </p>

                    <ol class="mt-8 space-y-5">
                        @foreach ($page['onboardingSteps'] as $step)
                            <li class="flex items-start gap-4">
                                <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-blue-200 bg-blue-50 text-xs font-bold tabular-nums text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300">
                                    {{ $step['step'] }}
                                </span>
                                <div>
                                    <h3 class="text-sm font-semibold text-zinc-950 dark:text-white">
                                        {{ $step['title'] }}
                                    </h3>
                                    <p class="mt-1 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                                        {{ $step['description'] }}
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </div>

                <div class="lg:col-span-6">
                    <x-landing.media-slot :slot="$page['media']['workflow_onboarding']" />
                </div>
            </div>
        </div>
    </section>

    <!-- Interactive Alpine.js feature showcase tabs with CMS media slots -->
    <section
        x-data="{ activeTab: 'invoicing' }"
        class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8"
    >
        <div class="max-w-2xl">
            <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                {{ __('landing.home.showcase_eyebrow') }}
            </p>
            <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                {{ __('landing.home.showcase_title') }}
            </h2>
            <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400 sm:text-base">
                {{ __('landing.home.showcase_subtitle') }}
            </p>
        </div>

        <!-- Tab pill selector -->
        <div class="mt-8 flex flex-wrap gap-2">
            @foreach ($page['showcaseTabs'] as $tab)
                <button
                    type="button"
                    @click="activeTab = '{{ $tab['id'] }}'"
                    :class="activeTab === '{{ $tab['id'] }}'
                        ? 'bg-blue-600 text-white border-blue-600'
                        : 'bg-white text-zinc-700 border-zinc-200 hover:bg-zinc-50 dark:bg-[#18181B] dark:text-zinc-300 dark:border-white/10 dark:hover:bg-white/5'"
                    class="rounded-lg border px-4 py-2 text-sm font-semibold transition"
                >
                    {{ $tab['label'] }}
                </button>
            @endforeach
        </div>

        <!-- Active tab detail panel -->
        <div class="mt-8">
            @foreach ($page['showcaseTabs'] as $tab)
                <div
                    x-show="activeTab === '{{ $tab['id'] }}'"
                    @if ($tab['id'] !== 'invoicing') x-cloak @endif
                    class="grid grid-cols-1 items-center gap-10 rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-[#18181B] sm:p-8 lg:grid-cols-12"
                >
                    <div class="lg:col-span-5">
                        <h3 class="text-xl font-bold tracking-tight text-zinc-950 dark:text-white">
                            {{ $tab['title'] }}
                        </h3>
                        <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                            {{ $tab['description'] }}
                        </p>
                        <ul class="mt-5 space-y-2.5 text-sm text-zinc-700 dark:text-zinc-300">
                            @foreach ($tab['bullets'] as $bullet)
                                <li class="flex items-start gap-2.5">
                                    <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
                                    <span>{{ $bullet }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <div class="mt-6">
                            <a href="{{ route('platform.features') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-blue-600 hover:underline dark:text-blue-400">
                                <span>{{ __('landing.cta.explore_features') }}</span>
                                <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                            </a>
                        </div>
                    </div>

                    <div class="lg:col-span-7">
                        <x-landing.media-slot :slot="$tab['media']" />
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <!-- Dynamic SaaS pricing preview powered 100% by SaasCatalogPricingService -->
    <section
        x-data="{ billing: 'annual' }"
        class="border-y border-zinc-200 bg-white py-20 dark:border-white/10 dark:bg-[#18181B]"
    >
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col items-start justify-between gap-6 md:flex-row md:items-end">
                <div class="max-w-2xl">
                    <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                        {{ __('landing.home.pricing_eyebrow') }}
                    </p>
                    <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                        {{ __('landing.home.pricing_title') }}
                    </h2>
                    <p class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400 sm:text-base">
                        {{ __('landing.home.pricing_subtitle') }}
                    </p>
                </div>

                <!-- Annual / Monthly toggle switch with dynamic savings badge -->
                <div class="inline-flex items-center rounded-xl border border-zinc-200 bg-zinc-100 p-1 dark:border-white/10 dark:bg-zinc-800">
                    <button
                        type="button"
                        @click="billing = 'annual'"
                        :class="billing === 'annual' ? 'bg-white text-zinc-950 shadow-xs dark:bg-[#18181B] dark:text-white' : 'text-zinc-600 dark:text-zinc-400'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition"
                    >
                        <span>{{ __('landing.pricing.billing_annual') }}</span>
                        @if ($page['maxYearlySavingsPercent'] > 0)
                            <span class="rounded-md bg-emerald-100 px-2 py-0.5 text-[11px] font-bold tabular-nums text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">
                                {{ __('landing.pricing.save_per_year') }} {{ $page['maxYearlySavingsPercent'] }}%
                            </span>
                        @endif
                    </button>
                    <button
                        type="button"
                        @click="billing = 'monthly'"
                        :class="billing === 'monthly' ? 'bg-white text-zinc-950 shadow-xs dark:bg-[#18181B] dark:text-white' : 'text-zinc-600 dark:text-zinc-400'"
                        class="rounded-lg px-4 py-2 text-sm font-semibold transition"
                    >
                        {{ __('landing.pricing.billing_monthly') }}
                    </button>
                </div>
            </div>

            <!-- Dynamic SaaS bundle cards with strikethrough promo pricing and centralized feature highlights -->
            <div class="mt-10 grid grid-cols-1 gap-6 lg:grid-cols-3">
                @foreach ($page['bundles'] as $bundle)
                    <article class="flex flex-col justify-between rounded-2xl border {{ $bundle['is_popular'] ? 'border-blue-600 ring-1 ring-blue-600' : 'border-zinc-200 dark:border-white/10' }} bg-zinc-50/50 p-6 dark:bg-[#09090B]/60">
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h3 class="text-lg font-bold text-zinc-950 dark:text-white">
                                    {{ $bundle['name'] }}
                                </h3>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @if (! empty($bundle['promo_badge']))
                                        <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">
                                            {{ $bundle['promo_badge'] }}
                                        </span>
                                    @endif
                                    @if (! empty($bundle['badge_label']))
                                        <span class="rounded-full bg-blue-600 px-2.5 py-0.5 text-xs font-semibold text-white">
                                            {{ $bundle['badge_label'] }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                                {{ $bundle['description'] }}
                            </p>

                            <!-- Annual vs Monthly pre-formatted bcmath normal and strikethrough promo prices -->
                            <div class="mt-5 border-b border-zinc-200 pb-5 dark:border-white/10">
                                <div x-show="billing === 'annual'">
                                    @if ($bundle['has_active_yearly_promo'])
                                        <p class="text-sm tabular-nums text-zinc-400 line-through dark:text-zinc-500">
                                            {{ $bundle['yearly_normal_formatted'] }} {{ __('landing.pricing.per_year') }}
                                        </p>
                                    @endif
                                    <p class="text-3xl font-bold tracking-tight tabular-nums text-zinc-950 dark:text-white">
                                        {{ $bundle['yearly_monthly_equivalent_formatted'] }}
                                        <span class="text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ __('landing.pricing.per_month') }}</span>
                                    </p>
                                    <p class="mt-1 text-xs tabular-nums text-zinc-500 dark:text-zinc-400">
                                        {{ __('landing.pricing.billed_annually') }} {{ $bundle['yearly_effective_formatted'] }}
                                        @if ($bundle['has_yearly_discount'])
                                            &bull; <span class="font-semibold text-emerald-600 dark:text-emerald-400">{{ __('landing.pricing.save_per_year') }} {{ $bundle['yearly_savings_formatted'] }} ({{ $bundle['yearly_savings_percent'] }}%)</span>
                                        @endif
                                    </p>
                                </div>
                                <div x-show="billing === 'monthly'" x-cloak>
                                    @if ($bundle['has_active_monthly_promo'])
                                        <p class="text-sm tabular-nums text-zinc-400 line-through dark:text-zinc-500">
                                            {{ $bundle['monthly_normal_formatted'] }}
                                        </p>
                                    @endif
                                    <p class="text-3xl font-bold tracking-tight tabular-nums text-zinc-950 dark:text-white">
                                        {{ $bundle['monthly_effective_formatted'] }}
                                        @if (! $bundle['is_free_monthly'])
                                            <span class="text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ __('landing.pricing.per_month') }}</span>
                                        @endif
                                    </p>
                                </div>
                            </div>

                            <!-- Centralized Backoffice feature highlights checklist -->
                            <ul class="mt-5 space-y-2.5 text-sm">
                                @foreach ($bundle['features'] as $feature)
                                    <li class="flex items-start gap-2 {{ $feature['included'] ? 'text-zinc-700 dark:text-zinc-300' : 'text-zinc-400 line-through dark:text-zinc-500' }}">
                                        @if ($feature['included'])
                                            <x-filament::icon icon="heroicon-m-check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
                                        @else
                                            <x-filament::icon icon="heroicon-m-x-mark" class="mt-0.5 h-4 w-4 shrink-0 text-zinc-400 dark:text-zinc-600" />
                                        @endif
                                        <span>{{ $feature['label'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <div class="mt-7">
                            <a
                                href="/app/register"
                                class="inline-flex w-full items-center justify-center rounded-lg px-4 py-2.5 text-sm font-semibold transition {{ $bundle['is_popular'] ? 'bg-blue-600 text-white hover:bg-blue-700' : 'border border-zinc-300 bg-white text-zinc-900 hover:bg-zinc-50 dark:border-white/15 dark:bg-[#18181B] dark:text-white dark:hover:bg-white/5' }}"
                            >
                                {{ __('landing.cta.choose_plan') }}
                            </a>
                        </div>
                    </article>
                @endforeach
            </div>

            <div class="mt-8 text-center">
                <a href="{{ route('platform.pricing') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-blue-600 hover:underline dark:text-blue-400">
                    <span>{{ __('landing.cta.view_pricing') }}</span>
                    <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                </a>
            </div>
        </div>
    </section>

    <!-- Customer testimonials sourced from CMS -->
    @if (count($page['testimonials']) > 0)
        <section
            x-data="landingReveal()"
            :class="revealed ? 'is-revealed' : ''"
            class="landing-reveal mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8"
        >
            <div class="max-w-2xl">
                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                    {{ __('landing.home.testimonials_eyebrow') }}
                </p>
                <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                    {{ __('landing.home.testimonials_title') }}
                </h2>
            </div>

            <div class="mt-10 grid grid-cols-1 gap-6 md:grid-cols-3">
                @foreach ($page['testimonials'] as $testimonial)
                    <article class="flex flex-col justify-between rounded-xl border border-zinc-200 bg-white p-6 shadow-2xs dark:border-white/10 dark:bg-[#18181B]">
                        <div>
                            <div class="flex items-center gap-1 text-amber-500">
                                @for ($star = 0; $star < $testimonial['rating']; $star++)
                                    <x-filament::icon icon="heroicon-s-star" class="h-4 w-4" />
                                @endfor
                            </div>
                            <p class="mt-4 text-sm leading-relaxed text-zinc-700 dark:text-zinc-300">
                                &ldquo;{{ $testimonial['quote'] }}&rdquo;
                            </p>
                        </div>

                        <div class="mt-6 flex items-center gap-3 border-t border-zinc-100 pt-4 dark:border-white/10">
                            @if (! empty($testimonial['avatar_url']))
                                <img src="{{ $testimonial['avatar_url'] }}" alt="{{ $testimonial['author_name'] }}" class="h-10 w-10 rounded-full object-cover" />
                            @else
                                <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-blue-50 text-xs font-bold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                                    {{ $testimonial['initials'] }}
                                </span>
                            @endif
                            <div>
                                <p class="text-sm font-semibold text-zinc-950 dark:text-white">{{ $testimonial['author_name'] }}</p>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $testimonial['author_role'] }} &bull; {{ $testimonial['company_name'] }}</p>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    <!-- Latest 3 published SEO blog posts preview strip -->
    @if (count($page['latestPosts']) > 0)
        <section class="border-t border-zinc-200 bg-white py-20 dark:border-white/10 dark:bg-[#18181B]">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-end">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                            {{ __('landing.home.blog_eyebrow') }}
                        </p>
                        <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                            {{ __('landing.home.blog_title') }}
                        </h2>
                    </div>
                    <a href="{{ route('platform.blog.index') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-blue-600 hover:underline dark:text-blue-400">
                        <span>{{ __('landing.cta.view_all_blog') }}</span>
                        <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                    </a>
                </div>

                <div class="mt-10 grid grid-cols-1 gap-6 md:grid-cols-3">
                    @foreach ($page['latestPosts'] as $post)
                        <article class="flex flex-col overflow-hidden rounded-xl border border-zinc-200 bg-zinc-50/50 transition hover:border-blue-300 dark:border-white/10 dark:bg-[#09090B]/60 dark:hover:border-blue-500/40">
                            @if (! empty($post['cover_url']))
                                <img src="{{ $post['cover_url'] }}" alt="{{ $post['title'] }}" loading="lazy" class="aspect-[16/9] w-full object-cover" />
                            @else
                                <div class="flex aspect-[16/9] items-center justify-center border-b border-dashed border-zinc-300 bg-zinc-100/80 text-zinc-400 dark:border-white/15 dark:bg-[#18181B]">
                                    <x-filament::icon icon="heroicon-o-newspaper" class="h-8 w-8" />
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
                                    <p class="mt-2 line-clamp-2 text-sm text-zinc-600 dark:text-zinc-400">
                                        {{ $post['excerpt'] }}
                                    </p>
                                </div>

                                <div class="mt-5 flex items-center justify-between text-xs text-zinc-500 dark:text-zinc-400">
                                    <span>{{ $post['published_date'] }}</span>
                                    <a href="{{ $post['url'] }}" class="font-semibold text-blue-600 hover:underline dark:text-blue-400">
                                        {{ __('landing.cta.read_more') }}
                                    </a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <!-- CMS-managed FAQ accordion section -->
    @if (count($page['faqs']) > 0)
        <section
            x-data="{ openId: {{ $page['faqs'][0]['id'] }} }"
            class="border-t border-zinc-200 bg-zinc-50 py-20 dark:border-white/10 dark:bg-[#09090B]"
        >
            <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
                <div class="text-center">
                    <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                        {{ __('landing.home.faq_eyebrow') }}
                    </p>
                    <h2 class="mt-2 text-2xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-3xl">
                        {{ __('landing.home.faq_title') }}
                    </h2>
                </div>

                <div class="mt-10 divide-y divide-zinc-200 rounded-2xl border border-zinc-200 bg-white dark:divide-white/10 dark:border-white/10 dark:bg-[#18181B]">
                    @foreach ($page['faqs'] as $faq)
                        <div class="p-5 sm:p-6">
                            <button
                                type="button"
                                @click="openId = openId === {{ $faq['id'] }} ? null : {{ $faq['id'] }}"
                                class="flex w-full items-center justify-between gap-4 text-left"
                            >
                                <span class="text-sm font-semibold text-zinc-950 dark:text-white sm:text-base">
                                    {{ $faq['question'] }}
                                </span>
                                <span
                                    :class="openId === {{ $faq['id'] }} ? 'rotate-180' : ''"
                                    class="shrink-0 text-zinc-400 transition-transform duration-200"
                                >
                                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5" />
                                </span>
                            </button>
                            <div
                                x-show="openId === {{ $faq['id'] }}"
                                x-cloak
                                class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400"
                            >
                                {{ $faq['answer'] }}
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <!-- Closing high-conversion Free Trial CTA band -->
    <section class="border-t border-zinc-200 bg-white py-20 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-2xl border border-blue-200 bg-blue-600 px-6 py-12 text-center text-white shadow-sm dark:border-blue-500/30 sm:px-12">
                <h2 class="text-2xl font-bold tracking-tight sm:text-3xl">
                    {{ __('landing.home.closing_title') }}
                </h2>
                <p class="mx-auto mt-3 max-w-2xl text-sm leading-relaxed text-blue-100 sm:text-base">
                    {{ __('landing.home.closing_subtitle') }}
                </p>
                <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                    <a
                        href="/app/register"
                        class="inline-flex items-center gap-2 rounded-lg bg-white px-5 py-3 text-sm font-semibold text-blue-700 shadow-xs transition hover:bg-blue-50"
                    >
                        <span>{{ __('landing.cta.start_free_trial') }}</span>
                        <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" />
                    </a>
                    <a
                        href="{{ route('platform.pricing') }}"
                        class="inline-flex items-center rounded-lg border border-white/30 px-5 py-3 text-sm font-semibold text-white transition hover:bg-white/10"
                    >
                        {{ __('landing.cta.view_pricing') }}
                    </a>
                </div>
            </div>
        </div>
    </section>
</x-landing.layout>

