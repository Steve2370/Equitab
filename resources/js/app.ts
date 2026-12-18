import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import FlashToastBridge from './Components/FlashToastBridge.vue';
import { installReveal } from './utils/reveal';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

(window as any).Pusher = Pusher;

(window as any).Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
});

// La marque s'écrit « Equitab » : on ne dépend pas de VITE_APP_NAME, dont la
// valeur en production a déjà affiché une autre graphie dans les titres que
// Google indexe. Un titre qui contient déjà la marque n'est pas suffixé une
// deuxième fois (« Partager Netflix - Equitab - Equitab »).
const appName = 'Equitab';

installReveal();

createInertiaApp({
    title: (title) => {
        if (!title) return appName;
        return /equitab/i.test(title) ? title : `${title} - ${appName}`;
    },
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ) as any,
    setup({ el, App, props, plugin }) {
        // FlashToastBridge est monté en frère de App (pas un wrapper autour),
        // pour exister sur toutes les pages sans dépendre d'un layout
        // particulier - voir ce fichier pour le pourquoi.
        return createApp({ render: () => [h(App, props), h(FlashToastBridge)] })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});
