import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echoInstance = null;

export function initEcho(reverbConfig = {}) {
    if (echoInstance) {
        return echoInstance;
    }

    const key = reverbConfig.key || import.meta.env.VITE_REVERB_APP_KEY;
    const host = reverbConfig.host || import.meta.env.VITE_REVERB_HOST || window.location.hostname;
    const port = Number(reverbConfig.port || import.meta.env.VITE_REVERB_PORT || 8080);
    const scheme = reverbConfig.scheme || import.meta.env.VITE_REVERB_SCHEME || 'http';

    if (!key) {
        return null;
    }

    window.Pusher = Pusher;

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    echoInstance = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
        authEndpoint: '/broadcasting/auth',
        auth: {
            headers: {
                'X-CSRF-TOKEN': csrfToken,
            },
        },
    });

    window.Echo = echoInstance;

    return echoInstance;
}

export function getEcho() {
    return echoInstance;
}
