<!-- Dynamic SaaS pricing page featuring Annual (35% off via bcmath) vs Monthly toggle, add-ons, matrix, and pricing FAQs -->
<x-landing.layout :layout="$layout">
    <!-- Pricing header + interactive billing cycle switcher -->
    <section
        x-data="{ billing: 'annual' }"
        class="border-b border-gray-200 bg-white py-16 dark:border-white/10 dark:bg-gray-900"
    >
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-3xl text-center">
                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                    {{ __('landing.pricing.eyebrow') }}
                </p>
                <h1 class="mt-3 text-3xl font-bold tracking-tight text-gray-950 dark:text-white sm:text-4xl">
                    {{ __('landing.pricing.title') }}
                </h1>
                <p class="mt-4 text-base text-gray-600 dark:text-gray-400">
                    {{ __('landing.pricing.subtitle') }}
                </p>

                <!-- Annual / Monthly toggle -->
                <div class="mt-8 inline-flex items-center rounded-xl border border-gray-200 bg-gray-100 p-1 dark:border-white/10 dark:bg-gray-800">
                    <button
                        type="button"
                        @click="billing = 'annual'"
                        :class="billing === 'annual' ? 'bg-white text-gray-950 shadow-xs dark:bg-gray-900 dark:text-white' : 'text-gray-600 dark:text-gray-400'"
                        class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition"
                    >
                        <span>{{ __('landing.pricing.billing_annual') }}</span>
                        <span class="rounded-md bg-emerald-100 px-2 py-0.5 text-[11px] font-bold text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">
                            {{ __('landing.pricing.save_badge') }}
                        </span>
                    </button>
                    <button
                        type="button"
                        @click="billing = 'monthly'"
                        :class="billing === 'monthly' ? 'bg-white text-gray-950 shadow-xs dark:bg-gray-900 dark:text-white' : 'text-gray-600 dark:text-gray-400'"
                        class="rounded-lg px-4 py-2 text-sm font-semibold transition"
                    >
                        {{ __('landing.pricing.billing_monthly') }}
                    </button>
                </div>
            </div>

            <!-- Dynamic SaasBundle cards -->
            <div class="mt-12 grid grid-cols-1 gap-6 lg:grid-cols-3">
                @foreach ($page['bundles'] as $bundle)
                    <article class="flex flex-col justify-between rounded-2xl border {{ $bundle['is_popular'] ? 'border-blue-600 ring-1 ring-blue-600' : 'border-gray-200 dark:border-white/10' }} bg-gray-50/50 p-6 dark:bg-gray-950/60">
                        <div>
                            <div class="flex items-center justify-between gap-2">
                                <h2 class="text-lg font-bold text-gray-950 dark:text-white">
                                    {{ $bundle['name'] }}
                                </h2>
                                @if ($bundle['is_popular'])
                                    <span class="rounded-full bg-blue-600 px-2.5 py-0.5 text-xs font-semibold text-white">
                                        {{ __('landing.pricing.popular_badge') }}
                                    </span>
                                @endif
                            </div>

                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                                {{ $bundle['description'] }}
                            </p>

                            <div class="mt-5 border-b border-gray-200 pb-5 dark:border-white/10">
                                <div x-show="billing === 'annual'">
                                    <p class="text-3xl font-bold tracking-tight tabular-nums text-gray-950 dark:text-white">
                                        {{ $bundle['formatted_annual_monthly_price'] }}
                                        <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('landing.pricing.per_month') }}</span>
                                    </p>
                                    <p class="mt-1 text-xs tabular-nums text-gray-500 dark:text-gray-400">
                                        {{ __('landing.pricing.billed_annually') }} {{ $bundle['formatted_annual_total_price'] }} &bull;
                                        <span class="font-semibold text-emerald-600 dark:text-emerald-400">{{ __('landing.pricing.save_per_year') }} {{ $bundle['formatted_annual_savings'] }}</span>
                                    </p>
                                </div>
                                <div x-show="billing === 'monthly'" x-cloak>
                                    <p class="text-3xl font-bold tracking-tight tabular-nums text-gray-950 dark:text-white">
                                        {{ $bundle['formatted_monthly_price'] }}
                                        <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('landing.pricing.per_month') }}</span>
                                    </p>
                                </div>
                            </div>

                            <ul class="mt-5 space-y-2.5 text-sm text-gray-700 dark:text-gray-300">
                                <li class="flex items-start gap-2">
                                    <x-filament::icon icon="heroicon-m-check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
                                    <span>{{ __('landing.pricing.core_included') }}</span>
                                </li>
                                @foreach ($bundle['included_modules'] as $includedModule)
                                    <li class="flex items-start gap-2">
                                        <x-filament::icon icon="heroicon-m-check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
                                        <span class="font-medium text-gray-900 dark:text-white">{{ $includedModule }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <div class="mt-7">
                            <a
                                href="/app/register"
                                class="inline-flex w-full items-center justify-center rounded-lg px-4 py-2.5 text-sm font-semibold transition {{ $bundle['is_popular'] ? 'bg-blue-600 text-white hover:bg-blue-700' : 'border border-gray-300 bg-white text-gray-900 hover:bg-gray-50 dark:border-white/15 dark:bg-gray-900 dark:text-white dark:hover:bg-white/5' }}"
                            >
                                {{ __('landing.cta.choose_plan') }}
                            </a>
                        </div>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    <!-- Dynamic SaasModule add-on catalog -->
    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
        <div class="max-w-2xl">
            <h2 class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">
                {{ __('landing.pricing.addons_title') }}
            </h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                {{ __('landing.pricing.addons_subtitle') }}
            </p>
        </div>

        <div class="mt-8 grid grid-cols-1 gap-5 md:grid-cols-3">
            @foreach ($page['modules'] as $module)
                <article class="rounded-xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-gray-900">
                    <span class="rounded-md bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-700 dark:bg-blue-500/15 dark:text-blue-300">
                        {{ $module['badge_label'] }}
                    </span>
                    <h3 class="mt-3 text-base font-bold text-gray-950 dark:text-white">
                        {{ $module['name'] }}
                    </h3>
                    <p class="mt-2 text-xl font-bold tabular-nums text-gray-950 dark:text-white">
                        {{ $module['formatted_monthly_price'] }}
                        <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('landing.pricing.per_month') }}</span>
                    </p>
                </article>
            @endforeach
        </div>

        <!-- Feature comparison matrix -->
        <div class="mt-16">
            <h2 class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">
                {{ __('landing.pricing.matrix_title') }}
            </h2>

            <div class="mt-6 overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                        <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wider text-gray-600 dark:bg-white/5 dark:text-gray-300">
                            <tr>
                                <th class="px-5 py-3.5">{{ __('landing.pricing.matrix_feature') }}</th>
                                <th class="px-5 py-3.5 text-center">Starter</th>
                                <th class="px-5 py-3.5 text-center text-blue-600 dark:text-blue-400">Pro</th>
                                <th class="px-5 py-3.5 text-center">Elite</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($page['matrixRows'] as $row)
                                <tr>
                                    <td class="px-5 py-3.5 font-medium text-gray-900 dark:text-gray-100">{{ $row['label'] }}</td>
                                    <td class="px-5 py-3.5 text-center text-xs font-semibold text-gray-600 dark:text-gray-400">{{ $row['starter'] }}</td>
                                    <td class="px-5 py-3.5 text-center text-xs font-semibold text-blue-600 dark:text-blue-400">{{ $row['pro'] }}</td>
                                    <td class="px-5 py-3.5 text-center text-xs font-semibold text-emerald-600 dark:text-emerald-400">{{ $row['elite'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <!-- Pricing FAQs sourced from CMS -->
    @if (count($page['faqs']) > 0)
        <section
            x-data="{ openId: {{ $page['faqs'][0]['id'] }} }"
            class="border-t border-gray-200 bg-white py-16 dark:border-white/10 dark:bg-gray-900"
        >
            <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
                <h2 class="text-center text-2xl font-bold tracking-tight text-gray-950 dark:text-white">
                    {{ __('landing.pricing.faq_title') }}
                </h2>

                <div class="mt-8 divide-y divide-gray-200 rounded-2xl border border-gray-200 bg-gray-50/50 dark:divide-white/10 dark:border-white/10 dark:bg-gray-950/60">
                    @foreach ($page['faqs'] as $faq)
                        <div class="p-5">
                            <button
                                type="button"
                                @click="openId = openId === {{ $faq['id'] }} ? null : {{ $faq['id'] }}"
                                class="flex w-full items-center justify-between gap-4 text-left"
                            >
                                <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $faq['question'] }}</span>
                                <span :class="openId === {{ $faq['id'] }} ? 'rotate-180' : ''" class="text-gray-400 transition-transform">
                                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5" />
                                </span>
                            </button>
                            <div x-show="openId === {{ $faq['id'] }}" x-cloak class="mt-3 text-sm leading-relaxed text-gray-600 dark:text-gray-400">
                                {{ $faq['answer'] }}
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif
</x-landing.layout>

