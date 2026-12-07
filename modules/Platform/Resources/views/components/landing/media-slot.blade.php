<!-- Managed CMS media slot rendering either an uploaded image or a rounded light-gray upload guidance placeholder -->
@if ($mediaSlot['has_image'] && ! empty($mediaSlot['image_url']))
    <figure class="overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-white/10 dark:bg-[#18181B]">
        <img
            src="{{ $mediaSlot['image_url'] }}"
            alt="{{ $mediaSlot['alt'] }}"
            loading="lazy"
            class="h-full w-full object-cover {{ $aspectClass }}"
        />
    </figure>
@else
    <!-- Subtle rounded light-gray placeholder box displaying CMS upload instructions -->
    <div
        data-media-slot-placeholder="{{ $mediaSlot['key'] }}"
        class="flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 bg-zinc-100/70 p-6 text-center dark:border-white/15 dark:bg-[#18181B]/80 {{ $aspectClass }}"
    >
        <div class="inline-flex h-12 w-12 items-center justify-center rounded-xl border border-zinc-200 bg-white text-zinc-500 shadow-xs dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-400">
            <x-filament::icon icon="heroicon-o-photo" class="h-6 w-6" />
        </div>

        <p class="mt-3 text-sm font-semibold text-zinc-800 dark:text-zinc-200">
            {{ $mediaSlot['title'] }}
        </p>

        <p class="mt-1.5 max-w-md text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
            {{ $mediaSlot['instruction'] }}
        </p>

        <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
            <span class="inline-flex items-center rounded-md border border-zinc-200 bg-white px-2.5 py-1 text-[11px] font-medium text-zinc-600 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-300">
                {{ __('landing.media.recommended_size') }}: {{ $mediaSlot['recommended_size'] }} ({{ $mediaSlot['aspect_ratio'] }})
            </span>
            <span class="inline-flex items-center rounded-md border border-zinc-200 bg-white px-2.5 py-1 font-mono text-[11px] text-zinc-500 dark:border-white/10 dark:bg-zinc-800 dark:text-zinc-400">
                {{ $mediaSlot['key'] }}
            </span>
        </div>
    </div>
@endif

