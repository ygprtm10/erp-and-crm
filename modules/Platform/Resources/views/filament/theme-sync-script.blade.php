<!-- Two-way cross-tab Dark Mode synchronization between Filament 5 panels and the public landing website (Zero PHP in Blade) -->
<script>
    (function () {
        if (window.__platformThemeSyncInitialized) {
            return;
        }
        window.__platformThemeSyncInitialized = true;

        var FILAMENT_KEY = 'filament:theme:mode';
        var SHARED_KEY = 'theme';
        var LEGACY_KEY = 'landing-theme';

        var normalizeMode = function (value) {
            return value === 'dark' || value === 'light' || value === 'system' ? value : null;
        };

        var resolveIsDark = function (mode) {
            if (mode === 'dark') {
                return true;
            }
            if (mode === 'light') {
                return false;
            }
            return Boolean(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
        };

        var applyMode = function (mode) {
            var valid = normalizeMode(mode) || 'system';
            var isDark = resolveIsDark(valid);

            window.theme = valid;
            document.documentElement.classList.toggle('dark', isDark);

            if (window.Alpine && typeof window.Alpine.store === 'function') {
                window.Alpine.store('theme', isDark ? 'dark' : 'light');
            }
        };

        /** One-time migration from legacy landing-theme and initial mirror between Filament key and shared theme key. */
        try {
            var legacy = normalizeMode(localStorage.getItem(LEGACY_KEY));
            var shared = normalizeMode(localStorage.getItem(SHARED_KEY));
            var filamentMode = normalizeMode(localStorage.getItem(FILAMENT_KEY));

            if (legacy) {
                localStorage.removeItem(LEGACY_KEY);
                if (!shared) {
                    shared = legacy;
                }
            }

            var initialMode = shared || filamentMode || 'system';

            if (shared && shared !== filamentMode) {
                localStorage.setItem(FILAMENT_KEY, shared);
                applyMode(shared);
            } else if (filamentMode && filamentMode !== shared) {
                localStorage.setItem(SHARED_KEY, filamentMode);
                applyMode(filamentMode);
            } else {
                applyMode(initialMode);
            }
        } catch (e) {}

        /** Mirror Filament's native theme-changed event to the shared localStorage 'theme' key for instant Landing Page sync. */
        window.addEventListener('theme-changed', function (event) {
            var mode = normalizeMode(event && event.detail);
            if (!mode) {
                return;
            }
            try {
                localStorage.setItem(SHARED_KEY, mode);
                localStorage.setItem(FILAMENT_KEY, mode);
            } catch (e) {}
        });

        /** React immediately when another browser tab (e.g. Landing Page or another panel) changes 'theme' or 'filament:theme:mode'. */
        window.addEventListener('storage', function (event) {
            if (!event || (event.key !== SHARED_KEY && event.key !== FILAMENT_KEY)) {
                return;
            }

            var nextMode = normalizeMode(event.newValue);
            if (!nextMode) {
                return;
            }

            try {
                if (event.key === SHARED_KEY && localStorage.getItem(FILAMENT_KEY) !== nextMode) {
                    localStorage.setItem(FILAMENT_KEY, nextMode);
                } else if (event.key === FILAMENT_KEY && localStorage.getItem(SHARED_KEY) !== nextMode) {
                    localStorage.setItem(SHARED_KEY, nextMode);
                }
            } catch (e) {}

            applyMode(nextMode);
        });
    })();
</script>
