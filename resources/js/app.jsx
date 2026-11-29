import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import DevToolsGuard from './components/dev-tools-guard';
import { initializeTheme } from './hooks/use-appearance';
import i18n from './lib/i18n';

createInertiaApp({
    title: (title) => title,
    resolve: (name) => resolvePageComponent(`./pages/${name}.jsx`, import.meta.glob('./pages/**/*.jsx')),
    setup({ el, App, props }) {
        const root = createRoot(el);

        // Samakan bahasa tersimpan di localStorage dengan locale yang masih aktif.
        // Locale yang dinonaktifkan admin tidak boleh tetap dipakai UI: server
        // sudah fallback (HandleLocale), jadi frontend harus ikut agar i18n dan
        // format_currency menunjuk bahasa/kurs yang sama.
        try {
            const activeLocales = props?.initialPage?.props?.locales ?? [];
            const stored = localStorage.getItem('language');
            const isActive = stored && activeLocales.some((locale) => locale.locale === stored);
            if (stored && !isActive && activeLocales.length > 0) {
                const fallback = activeLocales.some((locale) => locale.locale === 'id') ? 'id' : activeLocales[0].locale;
                localStorage.setItem('language', fallback);
                i18n.changeLanguage(fallback);
            }
        } catch {
            // abaikan: biarkan bahasa tersimpan apa adanya
        }

        root.render(
            <DevToolsGuard>
                <App {...props} />
            </DevToolsGuard>,
        );
    },
    progress: {
        color: 'var(--primary)',
    },
});

initializeTheme();
