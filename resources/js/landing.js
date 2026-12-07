/**
 * Public website interactivity helpers: dark mode switcher and reduced-motion scroll reveal.
 */
const registerLandingHelpers = () => {
    /**
     * Global dark-mode controller synchronized two-way with Filament panels via localStorage ('theme' and 'filament:theme:mode').
     */
    window.landingThemeToggle = () => ({
        isDark: document.documentElement.classList.contains('dark'),
        init() {
            const syncFromDom = () => {
                this.isDark = document.documentElement.classList.contains('dark');
            };

            window.addEventListener('platform-theme-synced', syncFromDom);
            window.addEventListener('storage', (event) => {
                if (event && (event.key === 'theme' || event.key === 'filament:theme:mode')) {
                    const nextMode = event.newValue;
                    const prefersDark = Boolean(
                        window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches,
                    );
                    const nextIsDark = nextMode === 'dark' || (nextMode === 'system' && prefersDark);
                    document.documentElement.classList.toggle('dark', nextIsDark);
                    this.isDark = nextIsDark;
                }
            });
        },
        toggle() {
            this.isDark = !this.isDark;
            const nextTheme = this.isDark ? 'dark' : 'light';
            document.documentElement.classList.toggle('dark', this.isDark);
            try {
                localStorage.setItem('theme', nextTheme);
                localStorage.setItem('filament:theme:mode', nextTheme);
            } catch {
                // Ignore storage errors in restricted browsing contexts.
            }
            window.dispatchEvent(new CustomEvent('platform-theme-synced', { detail: { mode: nextTheme, isDark: this.isDark } }));
        },
    });

    /**
     * Lightweight IntersectionObserver reveal helper for Alpine.js sections.
     */
    window.landingReveal = () => ({
        revealed: false,
        init() {
            const prefersReduced =
                typeof window.matchMedia === 'function' &&
                window.matchMedia('(prefers-reduced-motion: reduce)').matches;

            if (prefersReduced || typeof IntersectionObserver === 'undefined') {
                this.revealed = true;
                return;
            }

            const observer = new IntersectionObserver(
                (entries) => {
                    entries.forEach((entry) => {
                        if (entry.isIntersecting) {
                            this.revealed = true;
                            observer.disconnect();
                        }
                    });
                },
                { threshold: 0.08, rootMargin: '0px 0px -30px 0px' },
            );

            observer.observe(this.$el);
        },
    });
};

registerLandingHelpers();

