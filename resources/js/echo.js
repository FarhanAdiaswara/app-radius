import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { getCsrfHeaders } from './Utils/csrf';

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

    // Never allow insecure ws:// on an https:// page (e.g. behind Cloudflare Tunnel or reverse proxy)
    if (isHttps && (host === pageHost || isLoopbackHost)) {
        host = pageHost;
        port = pagePort;
        scheme = 'https';
    }

    if (!key) {
        return null;
    }

    window.Pusher = Pusher;

    echoInstance = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
        // Keep WebSocket alive under Cloudflare Tunnel's 100s idle timeout
        activityTimeout: 30000,
        pongTimeout: 15000,
        authEndpoint: '/broadcasting/auth',
        auth: {
            headers: getCsrfHeaders(),
        },
    });

    window.Echo = echoInstance;

    return echoInstance;
}

export function getEcho() {
    return echoInstance;
}
