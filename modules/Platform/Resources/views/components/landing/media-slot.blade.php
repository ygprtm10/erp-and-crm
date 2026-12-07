<!-- Managed CMS media slot rendering either an uploaded image or a rounded light-gray upload guidance placeholder -->
@if ($mediaSlot['has_image'] && ! empty($mediaSlot['image_url']))
    <figure class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-white/10 dark:bg-gray-900">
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
        class="flex flex-col items-center justify-center rounded-xl border border-dashed border-gray-300 bg-gray-100/70 p-6 text-center dark:border-gray-700 dark:bg-gray-900/60 {{ $aspectClass }}"
    >
        <div class="inline-flex h-12 w-12 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-500 shadow-xs dark:border-white/10 dark:bg-gray-800 dark:text-gray-400">
            <x-filament::icon icon="heroicon-o-photo" class="h-6 w-6" />
        </div>

        <p class="mt-3 text-sm font-semibold text-gray-800 dark:text-gray-200">
            {{ $mediaSlot['title'] }}
        </p>

        <p class="mt-1.5 max-w-md text-xs leading-relaxed text-gray-600 dark:text-gray-400">
            {{ $mediaSlot['instruction'] }}
        </p>

        <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
            <span class="inline-flex items-center rounded-md border border-gray-200 bg-white px-2.5 py-1 text-[11px] font-medium text-gray-600 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300">
                {{ __('landing.media.recommended_size') }}: {{ $mediaSlot['recommended_size'] }} ({{ $mediaSlot['aspect_ratio'] }})
            </span>
            <span class="inline-flex items-center rounded-md border border-gray-200 bg-white px-2.5 py-1 font-mono text-[11px] text-gray-500 dark:border-white/10 dark:bg-gray-800 dark:text-gray-400">
                {{ $mediaSlot['key'] }}
            </span>
        </div>
    </div>
@endif

