import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';

const pages = import.meta.glob('./Pages/**/*.vue');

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
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
    progress: {
        color: '#6366f1',
        showSpinner: false,
    },
});
