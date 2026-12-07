<!-- Public 4-column footer with Product, Solutions, Resources (Blog & Help Center), and Contact columns -->
<footer class="border-t border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
    <div class="mx-auto max-w-7xl px-4 py-14 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 gap-10 md:grid-cols-2 lg:grid-cols-4">
            <!-- Column 1: Brand summary and product links -->
            <div>
                <a href="{{ route('platform.landing') }}" class="flex items-center gap-2.5">
                    <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-blue-600 text-xs font-bold text-white">
                        {{ $layout['brand']['initials'] }}
                    </span>
                    <span class="text-base font-bold text-gray-950 dark:text-white">
                        {{ $layout['brand']['name'] }}
                    </span>
                </a>
                <p class="mt-3 text-sm leading-relaxed text-gray-600 dark:text-gray-400">
                    {{ $layout['brand']['tagline'] }}
                </p>
                <ul class="mt-5 space-y-2 text-sm text-gray-600 dark:text-gray-400">
                    <li><a href="{{ route('platform.features') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.features') }}</a></li>
                    <li><a href="{{ route('platform.pricing') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.pricing') }}</a></li>
                    <li><a href="/app/login" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.login') }}</a></li>
                    <li><a href="/app/register" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.cta.start_free_trial') }}</a></li>
                </ul>
            </div>

            <!-- Column 2: Industry solutions -->
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-950 dark:text-white">
                    {{ __('landing.footer.solutions_col') }}
                </h3>
                <ul class="mt-4 space-y-2.5 text-sm text-gray-600 dark:text-gray-400">
                    @foreach ($layout['navSolutions'] as $solution)
                        <li>
                            <a href="{{ $solution['url'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">
                                {{ $solution['title'] }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>

            <!-- Column 3: Resources including Blog, Help Center, and About -->
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-950 dark:text-white">
                    {{ __('landing.footer.resources_col') }}
                </h3>
                <ul class="mt-4 space-y-2.5 text-sm text-gray-600 dark:text-gray-400">
                    <li><a href="{{ route('platform.blog.index') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.blog') }}</a></li>
                    <li><a href="{{ route('platform.help.index') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.help_center') }}</a></li>
                    <li><a href="{{ route('platform.about') }}" class="hover:text-blue-600 dark:hover:text-blue-400">{{ __('landing.nav.about') }}</a></li>
                </ul>
            </div>

            <!-- Column 4: Support contact, office address, and social links -->
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-950 dark:text-white">
                    {{ __('landing.footer.contact_col') }}
                </h3>
                <ul class="mt-4 space-y-2.5 text-sm text-gray-600 dark:text-gray-400">
                    @if (! empty($layout['contact']['support_email']))
                        <li>
                            <a href="mailto:{{ $layout['contact']['support_email'] }}" class="hover:text-blue-600 dark:hover:text-blue-400">
                                {{ $layout['contact']['support_email'] }}
                            </a>
                        </li>
                    @endif
                    @if (! empty($layout['contact']['whatsapp_url']))
                        <li>
                            <a href="{{ $layout['contact']['whatsapp_url'] }}" target="_blank" rel="noopener noreferrer" class="font-medium text-blue-600 hover:underline dark:text-blue-400">
                                {{ __('landing.cta.contact_whatsapp') }}
                            </a>
                        </li>
                    @endif
                    @if (! empty($layout['contact']['office_address']))
                        <li class="leading-relaxed">
                            {{ $layout['contact']['office_address'] }}
                        </li>
                    @endif
                </ul>

                <!-- Optional social links managed from CMS settings -->
                <div class="mt-4 flex flex-wrap items-center gap-3 text-xs font-medium text-gray-500 dark:text-gray-400">
                    @if (! empty($layout['contact']['instagram_url']))
                        <a href="{{ $layout['contact']['instagram_url'] }}" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 dark:hover:text-white">Instagram</a>
                    @endif
                    @if (! empty($layout['contact']['linkedin_url']))
                        <a href="{{ $layout['contact']['linkedin_url'] }}" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 dark:hover:text-white">LinkedIn</a>
                    @endif
                    @if (! empty($layout['contact']['youtube_url']))
                        <a href="{{ $layout['contact']['youtube_url'] }}" target="_blank" rel="noopener noreferrer" class="hover:text-gray-900 dark:hover:text-white">YouTube</a>
                    @endif
                </div>
            </div>
        </div>

        <!-- Bottom copyright and Zero Fund Holding disclosure strip -->
        <div class="mt-12 flex flex-col items-start justify-between gap-3 border-t border-gray-200 pt-6 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400 sm:flex-row sm:items-center">
            <p>&copy; {{ $layout['currentYear'] }} {{ $layout['brand']['name'] }}. {{ __('landing.footer.rights') }}</p>
            <p>{{ __('landing.footer.byog_note') }}</p>
        </div>
    </div>
</footer>

