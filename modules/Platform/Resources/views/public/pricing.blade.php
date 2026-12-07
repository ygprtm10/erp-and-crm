<!-- Dynamic SaaS pricing page powered 100% by SaasCatalogPricingService (Zero PHP in Blade) -->
<x-landing.layout :layout="$layout">
    <!-- Pricing header and interactive billing cycle switcher -->
    <section
        x-data="{ billing: 'annual' }"
        class="border-b border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]"
    >
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-3xl text-center">
                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                    {{ __('landing.pricing.eyebrow') }}
                </p>
                <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                    {{ __('landing.pricing.title') }}
                </h1>
                <p class="mt-4 text-base text-zinc-600 dark:text-zinc-400">
                    {{ __('landing.pricing.subtitle') }}
                </p>

                <!-- Annual / Monthly toggle with dynamic savings percentage -->
                <div class="mt-8 inline-flex items-center rounded-xl border border-zinc-200 bg-zinc-100 p-1 dark:border-white/10 dark:bg-zinc-800">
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

            <!-- Dynamic SaasBundle cards with strikethrough promo pricing and centralized features -->
            <div class="mt-12 grid grid-cols-1 gap-6 lg:grid-cols-3">
                @foreach ($page['bundles'] as $bundle)
                    <article class="flex flex-col justify-between rounded-2xl border {{ $bundle['is_popular'] ? 'border-blue-600 ring-1 ring-blue-600' : 'border-zinc-200 dark:border-white/10' }} bg-zinc-50/50 p-6 dark:bg-[#09090B]/60">
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h2 class="text-lg font-bold text-zinc-950 dark:text-white">
                                    {{ $bundle['name'] }}
                                </h2>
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

                            <!-- Annual vs Monthly normal and strikethrough promo prices -->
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

                            <!-- Centralized feature highlights synchronized from catalog -->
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
        </div>
    </section>

    <!-- Dynamic SaasModule add-on catalog with optional strikethrough promo pricing -->
    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
        <div class="max-w-2xl">
            <h2 class="text-2xl font-bold tracking-tight text-zinc-950 dark:text-white">
                {{ __('landing.pricing.addons_title') }}
            </h2>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                {{ __('landing.pricing.addons_subtitle') }}
            </p>
        </div>

        <div class="mt-8 grid grid-cols-1 gap-5 md:grid-cols-3">
            @foreach ($page['modules'] as $module)
                <article class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-white/10 dark:bg-[#18181B]">
                    <span class="rounded-md bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                        {{ $module['badge_label'] }}
                    </span>
                    <h3 class="mt-3 text-base font-bold text-zinc-950 dark:text-white">
                        {{ $module['name'] }}
                    </h3>
                    @if (! empty($module['description']))
                        <p class="mt-1.5 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                            {{ $module['description'] }}
                        </p>
                    @endif
                    <div class="mt-3 tabular-nums">
                        @if ($module['has_active_monthly_promo'])
                            <p class="text-xs text-zinc-400 line-through dark:text-zinc-500">
                                {{ $module['monthly_normal_formatted'] }}
                            </p>
                        @endif
                        <p class="text-xl font-bold text-zinc-950 dark:text-white">
                            {{ $module['monthly_effective_formatted'] }}
                            <span class="text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ __('landing.pricing.per_month') }}</span>
                        </p>
                    </div>
                </article>
            @endforeach
        </div>

        <!-- Dynamic feature comparison matrix derived from Backoffice bundle feature_highlights -->
        @if (count($page['matrix']['rows']) > 0)
            <div class="mt-16">
                <h2 class="text-2xl font-bold tracking-tight text-zinc-950 dark:text-white">
                    {{ __('landing.pricing.matrix_title') }}
                </h2>

                <div class="mt-6 overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-white/10 dark:bg-[#18181B]">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-zinc-200 text-left text-sm dark:divide-white/10">
                            <thead class="bg-zinc-50 text-xs font-semibold uppercase tracking-wider text-zinc-600 dark:bg-white/5 dark:text-zinc-300">
                                <tr>
                                    <th class="px-5 py-3.5">{{ __('landing.pricing.matrix_feature') }}</th>
                                    @foreach ($page['matrix']['columns'] as $column)
                                        <th class="px-5 py-3.5 text-center {{ $column['is_popular'] ? 'text-blue-600 dark:text-blue-400' : '' }}">
                                            {{ $column['name'] }}
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-200 dark:divide-white/10">
                                @foreach ($page['matrix']['rows'] as $row)
                                    <tr>
                                        <td class="px-5 py-3.5 font-medium text-zinc-900 dark:text-zinc-100">{{ $row['label'] }}</td>
                                        @foreach ($page['matrix']['columns'] as $column)
                                            <td class="px-5 py-3.5 text-center">
                                                @if (! empty($row['values'][$column['slug']]))
                                                    <span class="inline-flex items-center justify-center text-emerald-600 dark:text-emerald-400">
                                                        <x-filament::icon icon="heroicon-m-check-circle" class="h-5 w-5" />
                                                    </span>
                                                @else
                                                    <span class="inline-flex items-center justify-center text-zinc-300 dark:text-zinc-600">
                                                        <x-filament::icon icon="heroicon-m-minus" class="h-4 w-4" />
                                                    </span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif
    </section>

    <!-- Pricing FAQs sourced from CMS -->
    @if (count($page['faqs']) > 0)
        <section
            x-data="{ openId: {{ $page['faqs'][0]['id'] }} }"
            class="border-t border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]"
        >
            <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
                <h2 class="text-center text-2xl font-bold tracking-tight text-zinc-950 dark:text-white">
                    {{ __('landing.pricing.faq_title') }}
                </h2>

                <div class="mt-8 divide-y divide-zinc-200 rounded-2xl border border-zinc-200 bg-zinc-50/50 dark:divide-white/10 dark:border-white/10 dark:bg-[#09090B]/60">
                    @foreach ($page['faqs'] as $faq)
                        <div class="p-5">
                            <button
                                type="button"
                                @click="openId = openId === {{ $faq['id'] }} ? null : {{ $faq['id'] }}"
                                class="flex w-full items-center justify-between gap-4 text-left"
                            >
                                <span class="text-sm font-semibold text-zinc-950 dark:text-white">{{ $faq['question'] }}</span>
                                <span :class="openId === {{ $faq['id'] }} ? 'rotate-180' : ''" class="text-zinc-400 transition-transform">
                                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5" />
                                </span>
                            </button>
                            <div x-show="openId === {{ $faq['id'] }}" x-cloak class="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                                {{ $faq['answer'] }}
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif
</x-landing.layout>
