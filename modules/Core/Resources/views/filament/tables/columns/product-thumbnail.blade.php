<!-- Product table thumbnail displaying the uploaded image or two-letter initials fallback -->
<div class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-gray-200 bg-gray-100 dark:border-white/10 dark:bg-white/5">
    @if ($getRecord()?->getImageUrl())
        <img
            src="{{ $getRecord()->getImageUrl() }}"
            alt="{{ $getRecord()->name }}"
            class="h-full w-full object-cover"
            loading="lazy"
        />
    @else
        <span class="select-none text-xs font-bold tracking-wider text-gray-600 dark:text-gray-300">
            {{ $getRecord()?->getInitials() ?? 'PR' }}
        </span>
    @endif
</div>

