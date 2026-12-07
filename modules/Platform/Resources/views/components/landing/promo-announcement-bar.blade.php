<!-- Slim full-width top promo announcement bar rendered above the public navbar (Zero PHP in Blade) -->
@if ($hasPromos)
    <div
        data-promo-announcement-bar="true"
        x-data="{
            signature: @js($dismissSignature),
            total: {{ $promoCount }},
            index: 0,
            copiedCode: null,
            dismissed: false,
            init() {
                try {
                    this.dismissed = sessionStorage.getItem('landing-promo-dismissed') === this.signature;
                } catch (e) {
                    this.dismissed = false;
                }
            },
            dismiss() {
                this.dismissed = true;
                try {
                    sessionStorage.setItem('landing-promo-dismissed', this.signature);
                } catch (e) {}
            },
            prev() {
                this.index = (this.index - 1 + this.total) % this.total;
            },
            next() {
                this.index = (this.index + 1) % this.total;
            },
            copyCode(code) {
                if (! code) return;
                navigator.clipboard?.writeText(code);
                this.copiedCode = code;
                setTimeout(() => {
                    if (this.copiedCode === code) {
                        this.copiedCode = null;
                    }
                }, 2000);
            }
        }"
        x-show="! dismissed"
        class="relative border-b border-white/10 bg-zinc-950 text-white dark:bg-blue-600"
    >
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-2 sm:px-6 lg:px-8">
            <!-- Optional left spacer / multi-promo prev-next controls -->
            <div class="flex shrink-0 items-center gap-1">
                @if ($hasMultiple)
                    <button
                        type="button"
                        @click="prev()"
                        aria-label="{{ __('landing.announcement.prev_aria') }}"
                        class="inline-flex h-6 w-6 items-center justify-center rounded-md text-white/75 transition hover:bg-white/15 hover:text-white"
                    >
                        <x-filament::icon icon="heroicon-m-chevron-left" class="h-3.5 w-3.5" />
                    </button>
                    <button
                        type="button"
                        @click="next()"
                        aria-label="{{ __('landing.announcement.next_aria') }}"
                        class="inline-flex h-6 w-6 items-center justify-center rounded-md text-white/75 transition hover:bg-white/15 hover:text-white"
                    >
                        <x-filament::icon icon="heroicon-m-chevron-right" class="h-3.5 w-3.5" />
                    </button>
                @endif
            </div>

            <!-- Centered single-row promo announcement content -->
            <div class="min-w-0 flex-1">
                @foreach ($promos as $idx => $promo)
                    <div
                        x-show="index === {{ $idx }}"
                        @if ($idx > 0) x-cloak @endif
                        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 text-center text-xs sm:text-sm"
                    >
                        <!-- Small PROMO pill badge -->
                        <span class="rounded-full bg-white/15 px-2 py-0.5 text-[11px] font-semibold tracking-wide text-white">
                            {{ __('landing.announcement.badge') }}
                        </span>

                        <!-- Concise localized promo headline and optional validity date -->
                        <span class="font-medium text-white/95">
                            {{ $promo['headline'] }}
                            @if (! empty($promo['valid_until_text']))
                                <span class="text-white/70">({{ $promo['valid_until_text'] }})</span>
                            @endif
                        </span>

                        <!-- Monospace promo code pill and 1-click copy button -->
                        <span class="inline-flex items-center gap-1.5">
                            <span class="hidden text-white/75 sm:inline">{{ __('landing.announcement.use_code') }}</span>
                            <span class="rounded border border-white/25 bg-white/15 px-2 py-0.5 font-mono text-xs font-semibold tracking-wide text-white">
                                {{ $promo['code'] }}
                            </span>
                            <button
                                type="button"
                                data-promo-code="{{ $promo['code'] }}"
                                @click="copyCode($el.dataset.promoCode || '')"
                                class="inline-flex items-center gap-1 rounded bg-white/15 px-2 py-0.5 text-xs font-semibold text-white transition hover:bg-white/25"
                            >
                                <span x-show="copiedCode !== '{{ $promo['code'] }}'">{{ __('landing.announcement.copy') }}</span>
                                <span x-show="copiedCode === '{{ $promo['code'] }}'" x-cloak>{{ __('landing.announcement.copied') }}</span>
                            </button>
                        </span>

                        <!-- Subtle pricing CTA link hidden when already on /harga -->
                        @if ($showPricingCta)
                            <a
                                href="{{ $promo['cta_url'] }}"
                                class="inline-flex items-center gap-0.5 font-semibold text-white underline decoration-white/40 underline-offset-2 transition hover:decoration-white"
                            >
                                <span>{{ __('landing.announcement.view_pricing') }}</span>
                                <span aria-hidden="true">&rarr;</span>
                            </a>
                        @endif
                    </div>
                @endforeach
            </div>

            <!-- Right-aligned dismiss button persisted in sessionStorage -->
            <button
                type="button"
                @click="dismiss()"
                aria-label="{{ __('landing.announcement.dismiss_aria') }}"
                class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md text-white/75 transition hover:bg-white/15 hover:text-white"
            >
                <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
            </button>
        </div>
    </div>
@endif
