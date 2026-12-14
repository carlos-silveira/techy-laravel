import './bootstrap';
import '../css/app.css';

import React from 'react';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import axios from 'axios';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { Toaster } from 'sonner';
import { route } from 'ziggy-js';
import ErrorBoundary from './Components/ErrorBoundary';

const appName = 'TechyNews';

createInertiaApp({
    title: (title) => title ? (title.includes(appName) ? title : `${title} | ${appName}`) : appName,
    resolve: (name) => {
        return resolvePageComponent(`./Pages/${name}.jsx`, import.meta.glob('./Pages/**/*.jsx')).catch(e => {
            console.error('Failed to load page component chunk:', e);
            if (e.name === 'TypeError' || e.message.includes('fetch') || e.message.includes('dynamically imported module')) {
                // If a chunk is missing (probably due to a new deploy), hard reload the page
                window.location.reload();
            }
            throw e;
        });
    },
    setup({ el, App, props }) {
        window.route = (name, params, absolute) =>
            route(name, params, absolute, props.initialPage.props.ziggy);

        const appElement = (
            <ErrorBoundary>
                <App {...props} />
                <Toaster theme="dark" position="bottom-right" />
            </ErrorBoundary>
        );

        try {
            if (el.hasChildNodes()) {
                hydrateRoot(el, appElement);
            } else {
                createRoot(el).render(appElement);
            }
        } catch (e) {
            console.error("REACT HYDRATION/MOUNT ERROR:", e);
            // Fallback to standard render if hydration fails
            createRoot(el).render(appElement);
        }
    },
    progress: {
        color: '#00b4ff',
    },
});

// Confirm JS-capable human page views & sync Inertia SPA navigations with Google Analytics 4
if (typeof window !== 'undefined') {
    const IGNORED_PREFIXES = ['/studio', '/dashboard', '/login', '/register', '/profile'];
    let lastConfirmedPath = null;
    let isFirstNavigation = true;

    const trackCurrentPage = () => {
        const pathname = window.location.pathname;
        const fullPath = pathname + window.location.search;

        if (IGNORED_PREFIXES.some((prefix) => pathname.startsWith(prefix))) {
            isFirstNavigation = false;
            return;
        }

        if (lastConfirmedPath !== fullPath) {
            lastConfirmedPath = fullPath;
            axios.post('/api/pv/confirm', { path: fullPath }).catch(() => {
                // Non-blocking analytics beacon
            });
        }

        // Send GA4 page_view on Inertia SPA transitions (initial page load is handled by gtag config in app.blade.php)
        if (!isFirstNavigation && typeof window.gtag === 'function') {
            window.gtag('event', 'page_view', {
                page_path: fullPath,
                page_location: window.location.href,
                page_title: document.title,
            });
        }
        isFirstNavigation = false;
    };

    router.on('navigate', trackCurrentPage);
    trackCurrentPage();
}