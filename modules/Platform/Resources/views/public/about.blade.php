<!-- About page highlighting product mission, BYOG Zero Fund Holding security, about_showcase media slot, and CMS contacts -->
<x-landing.layout :layout="$layout">
    <!-- About hero -->
    <section class="border-b border-zinc-200 bg-white py-16 dark:border-white/10 dark:bg-[#18181B]">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 items-center gap-10 lg:grid-cols-12">
                <div class="lg:col-span-6">
                    <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                        {{ __('landing.about.eyebrow') }}
                    </p>
                    <h1 class="mt-3 text-3xl font-bold tracking-tight text-zinc-950 dark:text-white sm:text-4xl">
                        {{ __('landing.about.title') }}
                    </h1>
                    <p class="mt-4 text-base leading-relaxed text-zinc-600 dark:text-zinc-400">
                        {{ __('landing.about.subtitle') }}
                    </p>
                </div>

                <div class="lg:col-span-6">
                    <x-landing.media-slot :slot="$page['mediaSlot']" />
                </div>
            </div>
        </div>
    </section>

    <!-- Zero Fund Holding security & accounting architecture pillars -->
    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
        <div class="max-w-2xl">
            <h2 class="text-2xl font-bold tracking-tight text-zinc-950 dark:text-white">
                {{ __('landing.about.byog_title') }}
            </h2>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                {{ __('landing.about.byog_subtitle') }}
            </p>
        </div>

        <div class="mt-8 grid grid-cols-1 gap-6 md:grid-cols-3">
            @foreach ($page['pillars'] as $pillar)
                <article class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-[#18181B]">
                    <h3 class="text-base font-bold text-zinc-950 dark:text-white">
                        {{ $pillar['title'] }}
                    </h3>
                    <p class="mt-2.5 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                        {{ $pillar['summary'] }}
                    </p>
                </article>
            @endforeach
        </div>

        <!-- CMS-managed contact box -->
        <div class="mt-14 rounded-2xl border border-zinc-200 bg-white p-8 dark:border-white/10 dark:bg-[#18181B]">
            <div class="grid grid-cols-1 gap-8 md:grid-cols-2">
                <div>
                    <h2 class="text-xl font-bold text-zinc-950 dark:text-white">
                        {{ __('landing.about.contact_title') }}
                    </h2>
                    <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                        {{ __('landing.about.contact_subtitle') }}
                    </p>
                    @if (! empty($layout['contact']['whatsapp_url']))
                        <div class="mt-6">
                            <a
                                href="{{ $layout['contact']['whatsapp_url'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-700"
                            >
                                <span>{{ __('landing.cta.contact_whatsapp') }}</span>
                                <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="h-4 w-4" />
                            </a>
                        </div>
                    @endif
                </div>

                <dl class="space-y-4 text-sm">
                    @if (! empty($layout['contact']['support_email']))
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">Email</dt>
                            <dd class="mt-1 font-medium text-zinc-950 dark:text-white">{{ $layout['contact']['support_email'] }}</dd>
                        </div>
                    @endif
                    @if (! empty($layout['contact']['whatsapp_number']))
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">WhatsApp</dt>
                            <dd class="mt-1 font-medium tabular-nums text-zinc-950 dark:text-white">{{ $layout['contact']['whatsapp_number'] }}</dd>
                        </div>
                    @endif
                    @if (! empty($layout['contact']['office_address']))
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">Alamat</dt>
                            <dd class="mt-1 text-zinc-700 dark:text-zinc-300">{{ $layout['contact']['office_address'] }}</dd>
                        </div>
                    @endif
                </dl>
            </div>
        </div>
    </section>
</x-landing.layout>

