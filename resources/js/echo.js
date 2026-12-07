import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echoInstance = null;

export function initEcho(reverbConfig = {}) {
    if (echoInstance) {
        return echoInstance;
    }

    const key = reverbConfig.key || import.meta.env.VITE_REVERB_APP_KEY;
    const isHttps = window.location.protocol === 'https:';
    const pageHost = window.location.hostname;
    const pagePort = Number(window.location.port || (isHttps ? 443 : 80));

    let host = reverbConfig.host || import.meta.env.VITE_REVERB_HOST || pageHost;
    let port = Number(reverbConfig.port || import.meta.env.VITE_REVERB_PORT || pagePort);
    let scheme = reverbConfig.scheme || import.meta.env.VITE_REVERB_SCHEME || (isHttps ? 'https' : 'http');

    // Never try to connect to loopback 127.0.0.1 when accessed remotely over LAN/WAN/domain
    const isLoopbackHost = host === '127.0.0.1' || host === 'localhost' || host === '0.0.0.0';
    const isPageRemote = pageHost !== '127.0.0.1' && pageHost !== 'localhost';
    if (isLoopbackHost && isPageRemote) {
        host = pageHost;
        port = pagePort;
        scheme = isHttps ? 'https' : 'http';
    }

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
