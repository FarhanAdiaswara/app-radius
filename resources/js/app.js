import { createApp, h } from 'vue';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { syncMetaCsrfToken } from './Utils/csrf';

const pages = import.meta.glob('./Pages/**/*.vue');

// Keep <meta name="csrf-token"> synchronized across every Inertia SPA visit (login, logout, password change, etc.)
router.on('navigate', (event) => {
    syncMetaCsrfToken(event.detail?.page?.props?.csrf_token);
});
router.on('success', (event) => {
    syncMetaCsrfToken(event.detail?.page?.props?.csrf_token);
});

createInertiaApp({
    title: (title) => (title ? `${title} — RadiusOps` : 'RadiusOps — FreeRADIUS & MikroTik'),
    resolve: async (name) => {
        const loader = pages[`./Pages/${name}.vue`];

        if (!loader) {
            throw new Error(`Inertia page not found: ./Pages/${name}.vue`);
        }

        return await loader();
    },
    setup({ el, App, props, plugin }) {
        syncMetaCsrfToken(props.initialPage?.props?.csrf_token);
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
    progress: {
        color: '#6366f1',
        showSpinner: false,
    },
});
