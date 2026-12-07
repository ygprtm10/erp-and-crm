/**
 * Public website interactivity helpers: dark mode switcher and reduced-motion scroll reveal.
 */
const registerLandingHelpers = () => {
    /**
     * Global dark-mode controller synchronized with localStorage and html.dark class.
     */
    window.landingThemeToggle = () => ({
        isDark: document.documentElement.classList.contains('dark'),
        toggle() {
            this.isDark = !this.isDark;
            document.documentElement.classList.toggle('dark', this.isDark);
            try {
                localStorage.setItem('landing-theme', this.isDark ? 'dark' : 'light');
            } catch {
                // Ignore storage errors in restricted browsing contexts.
            }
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

