<!-- Sticky Kledo-style navigation bar with Features mega-menu, Solutions dropdown, Resources dropdown, ID/EN switcher, and dark mode toggle -->
<header
    x-data="{ mobileOpen: false, activeMenu: null }"
    @keydown.escape.window="activeMenu = null; mobileOpen = false"
    class="sticky top-0 z-40 border-b border-zinc-200 bg-white/95 backdrop-blur dark:border-white/10 dark:bg-[#18181B]/90"
>
    <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-3.5 sm:px-6 lg:px-8">
        <!-- Brand logo linked to public home page -->
        <a href="{{ route('platform.landing') }}" class="flex shrink-0 items-center gap-2.5">
            @if (! empty($layout['brand']['logo_light_url']))
                <img
                    src="{{ $layout['brand']['logo_light_url'] }}"
                    alt="{{ $layout['brand']['name'] }}"
                    class="block h-8 w-auto max-w-[160px] object-contain dark:hidden"
                />
                <img
                    src="{{ $layout['brand']['logo_dark_url'] ?? $layout['brand']['logo_light_url'] }}"
                    alt="{{ $layout['brand']['name'] }}"
                    class="hidden h-8 w-auto max-w-[160px] object-contain dark:block"
                />
            @else
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-blue-600 text-xs font-bold tracking-wider text-white shadow-xs">
                    {{ $layout['brand']['initials'] }}
                </span>
                <span class="text-base font-bold tracking-tight text-zinc-950 dark:text-white">
                    {{ $layout['brand']['name'] }}
                </span>
            @endif
        </a>

        <!-- Desktop primary navigation links -->
        <nav class="hidden items-center gap-1 lg:flex" @mouseleave="activeMenu = null">
            <!-- Features 3-column mega-menu trigger -->
            <div class="relative" @mouseenter="activeMenu = 'features'">
                <button
                    type="button"
                    @click="activeMenu = activeMenu === 'features' ? null : 'features'"
                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-zinc-700 transition hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-white/5 dark:hover:text-white"
                >
                    <span>{{ __('landing.nav.features') }}</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4 text-zinc-400" />
                </button>

                <!-- 3-column Features mega-menu panel -->
                <div
                    x-show="activeMenu === 'features'"
                    x-cloak
                    x-transition.opacity.duration.150ms
                    class="absolute left-0 top-full mt-2 w-[740px] rounded-xl border border-zinc-200 bg-white p-5 shadow-xl dark:border-white/10 dark:bg-[#18181B]"
                >
                    <div class="grid grid-cols-3 gap-5">
                        @foreach ($layout['navFeatures'] as $column)
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                                    {{ $column['heading'] }}
                                </p>
                                <div class="mt-3 space-y-2">
                                    @foreach ($column['items'] as $item)
                                        <a
                                            href="{{ $item['url'] }}"
                                            class="block rounded-lg p-2 transition hover:bg-zinc-50 dark:hover:bg-white/5"
                                        >
                                            <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                                                {{ $item['title'] }}
                                            </p>
                                            <p class="mt-0.5 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                                                {{ $item['desc'] }}
                                            </p>
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <!-- Solutions industry dropdown trigger -->
            <div class="relative" @mouseenter="activeMenu = 'solutions'">
                <button
                    type="button"
                    @click="activeMenu = activeMenu === 'solutions' ? null : 'solutions'"
                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-zinc-700 transition hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-white/5 dark:hover:text-white"
                >
                    <span>{{ __('landing.nav.solutions') }}</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4 text-zinc-400" />
                </button>

                <!-- Industry solutions dropdown panel -->
                <div
                    x-show="activeMenu === 'solutions'"
                    x-cloak
                    x-transition.opacity.duration.150ms
                    class="absolute left-0 top-full mt-2 w-80 rounded-xl border border-zinc-200 bg-white p-3 shadow-xl dark:border-white/10 dark:bg-[#18181B]"
                >
                    @foreach ($layout['navSolutions'] as $solution)
                        <a
                            href="{{ $solution['url'] }}"
                            class="block rounded-lg p-2.5 transition hover:bg-zinc-50 dark:hover:bg-white/5"
                        >
                            <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                                {{ $solution['title'] }}
                            </p>
                            <p class="mt-0.5 text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                                {{ $solution['desc'] }}
                            </p>
                        </a>
                    @endforeach
                </div>
            </div>

            <!-- Pricing direct link -->
            <a
                href="{{ route('platform.pricing') }}"
                class="rounded-lg px-3 py-2 text-sm font-medium text-zinc-700 transition hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-white/5 dark:hover:text-white"
            >
                {{ __('landing.nav.pricing') }}
            </a>

            <!-- Resources dropdown (Blog, Help Center, About) -->
            <div class="relative" @mouseenter="activeMenu = 'resources'">
                <button
                    type="button"
                    @click="activeMenu = activeMenu === 'resources' ? null : 'resources'"
                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-zinc-700 transition hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-white/5 dark:hover:text-white"
                >
                    <span>{{ __('landing.nav.resources') }}</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4 text-zinc-400" />
                </button>

                <!-- Resources dropdown panel -->
                <div
                    x-show="activeMenu === 'resources'"
                    x-cloak
                    x-transition.opacity.duration.150ms
                    class="absolute left-0 top-full mt-2 w-72 rounded-xl border border-zinc-200 bg-white p-3 shadow-xl dark:border-white/10 dark:bg-[#18181B]"
                >
                    <a
                        href="{{ route('platform.blog.index') }}"
                        class="block rounded-lg p-2.5 transition hover:bg-zinc-50 dark:hover:bg-white/5"
                    >
                        <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ __('landing.nav.blog') }}
                        </p>
                        <p class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-400">
                            {{ __('landing.nav.blog_desc') }}
                        </p>
                    </a>
                    <a
                        href="{{ route('platform.help.index') }}"
                        class="block rounded-lg p-2.5 transition hover:bg-zinc-50 dark:hover:bg-white/5"
                    >
                        <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ __('landing.nav.help_center') }}
                        </p>
                        <p class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-400">
                            {{ __('landing.nav.help_center_desc') }}
                        </p>
                    </a>
                    <a
                        href="{{ route('platform.about') }}"
                        class="block rounded-lg p-2.5 transition hover:bg-zinc-50 dark:hover:bg-white/5"
                    >
                        <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ __('landing.nav.about') }}
                        </p>
                        <p class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-400">
                            {{ __('landing.nav.about_desc') }}
                        </p>
                    </a>
                </div>
            </div>
        </nav>

        <!-- Desktop right utility controls: ID/EN switcher, Dark/Light toggle, Sign In, and Try Free -->
        <div class="hidden items-center gap-2.5 lg:flex">
            <!-- Bilingual ID | EN switcher -->
            <div class="inline-flex items-center rounded-lg border border-zinc-200 bg-zinc-50 p-0.5 text-xs font-semibold dark:border-white/10 dark:bg-zinc-800">
                <a
                    href="{{ $layout['localeSwitchUrls']['id'] }}"
                    class="rounded-md px-2 py-1 transition {{ $layout['locale'] === 'id' ? 'bg-white text-blue-600 shadow-xs dark:bg-[#18181B] dark:text-blue-400' : 'text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white' }}"
                >
                    ID
                </a>
                <a
                    href="{{ $layout['localeSwitchUrls']['en'] }}"
                    class="rounded-md px-2 py-1 transition {{ $layout['locale'] === 'en' ? 'bg-white text-blue-600 shadow-xs dark:bg-[#18181B] dark:text-blue-400' : 'text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white' }}"
                >
                    EN
                </a>
            </div>

            <!-- Dark / Light mode toggle -->
            <button
                type="button"
                x-data="landingThemeToggle()"
                @click="toggle()"
                aria-label="{{ __('landing.nav.toggle_theme') }}"
                class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-zinc-200 bg-white text-zinc-600 transition hover:bg-zinc-100 hover:text-zinc-950 dark:border-white/10 dark:bg-[#18181B] dark:text-zinc-300 dark:hover:bg-white/5 dark:hover:text-white"
            >
                <span x-show="!isDark">
                    <x-filament::icon icon="heroicon-o-moon" class="h-4 w-4" />
                </span>
                <span x-show="isDark" x-cloak>
                    <x-filament::icon icon="heroicon-o-sun" class="h-4 w-4" />
                </span>
            </button>

            <!-- Tenant Sign In button -->
            <a
                href="/app/login"
                class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-3.5 py-2 text-sm font-semibold text-zinc-800 transition hover:bg-zinc-50 dark:border-white/15 dark:bg-[#18181B] dark:text-zinc-100 dark:hover:bg-white/5"
            >
                {{ __('landing.nav.login') }}
            </a>

            <!-- Free Trial registration CTA -->
            <a
                href="/app/register"
                class="inline-flex items-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-xs transition hover:bg-blue-700"
            >
                {{ __('landing.nav.try_free') }}
            </a>
        </div>

        <!-- Mobile utility bar: theme toggle and hamburger menu trigger -->
        <div class="flex items-center gap-2 lg:hidden">
            <button
                type="button"
                x-data="landingThemeToggle()"
                @click="toggle()"
                aria-label="{{ __('landing.nav.toggle_theme') }}"
                class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-zinc-200 bg-white text-zinc-600 dark:border-white/10 dark:bg-[#18181B] dark:text-zinc-300"
            >
                <span x-show="!isDark">
                    <x-filament::icon icon="heroicon-o-moon" class="h-4 w-4" />
                </span>
                <span x-show="isDark" x-cloak>
                    <x-filament::icon icon="heroicon-o-sun" class="h-4 w-4" />
                </span>
            </button>

            <button
                type="button"
                @click="mobileOpen = !mobileOpen"
                aria-label="{{ __('landing.nav.open_menu') }}"
                class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-zinc-200 bg-white text-zinc-700 dark:border-white/10 dark:bg-[#18181B] dark:text-zinc-200"
            >
                <span x-show="!mobileOpen">
                    <x-filament::icon icon="heroicon-o-bars-3" class="h-5 w-5" />
                </span>
                <span x-show="mobileOpen" x-cloak>
                    <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                </span>
            </button>
        </div>
    </div>

    <!-- Responsive mobile navigation drawer -->
    <div
        x-show="mobileOpen"
        x-cloak
        x-transition
        class="border-t border-zinc-200 bg-white px-4 py-4 dark:border-white/10 dark:bg-[#18181B] lg:hidden"
    >
        <div class="space-y-1">
            <a href="{{ route('platform.features') }}" class="block rounded-lg px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-100 dark:text-zinc-100 dark:hover:bg-white/5">
                {{ __('landing.nav.features') }}
            </a>
            <a href="{{ route('platform.solutions.index') }}" class="block rounded-lg px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-100 dark:text-zinc-100 dark:hover:bg-white/5">
                {{ __('landing.nav.solutions') }}
            </a>
            <a href="{{ route('platform.pricing') }}" class="block rounded-lg px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-100 dark:text-zinc-100 dark:hover:bg-white/5">
                {{ __('landing.nav.pricing') }}
            </a>
            <a href="{{ route('platform.blog.index') }}" class="block rounded-lg px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-100 dark:text-zinc-100 dark:hover:bg-white/5">
                {{ __('landing.nav.blog') }}
            </a>
            <a href="{{ route('platform.help.index') }}" class="block rounded-lg px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-100 dark:text-zinc-100 dark:hover:bg-white/5">
                {{ __('landing.nav.help_center') }}
            </a>
            <a href="{{ route('platform.about') }}" class="block rounded-lg px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-100 dark:text-zinc-100 dark:hover:bg-white/5">
                {{ __('landing.nav.about') }}
            </a>
        </div>

        <div class="mt-4 flex items-center justify-between border-t border-zinc-200 pt-4 dark:border-white/10">
            <div class="inline-flex items-center rounded-lg border border-zinc-200 bg-zinc-50 p-0.5 text-xs font-semibold dark:border-white/10 dark:bg-zinc-800">
                <a href="{{ $layout['localeSwitchUrls']['id'] }}" class="rounded-md px-2.5 py-1 {{ $layout['locale'] === 'id' ? 'bg-white text-blue-600 dark:bg-[#18181B] dark:text-blue-400' : 'text-zinc-600 dark:text-zinc-400' }}">ID</a>
                <a href="{{ $layout['localeSwitchUrls']['en'] }}" class="rounded-md px-2.5 py-1 {{ $layout['locale'] === 'en' ? 'bg-white text-blue-600 dark:bg-[#18181B] dark:text-blue-400' : 'text-zinc-600 dark:text-zinc-400' }}">EN</a>
            </div>
            <div class="flex items-center gap-2">
                <a href="/app/login" class="rounded-lg border border-zinc-300 px-3.5 py-2 text-sm font-semibold text-zinc-800 dark:border-white/15 dark:text-zinc-100">
                    {{ __('landing.nav.login') }}
                </a>
                <a href="/app/register" class="rounded-lg bg-blue-600 px-3.5 py-2 text-sm font-semibold text-white">
                    {{ __('landing.nav.try_free') }}
                </a>
            </div>
        </div>
    </div>
</header>

