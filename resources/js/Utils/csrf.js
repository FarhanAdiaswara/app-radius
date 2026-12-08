/**
 * Read Laravel's always-fresh XSRF-TOKEN cookie (automatically rotated on login/session regeneration).
 */
export function getXsrfCookieToken() {
    if (typeof document === 'undefined' || !document.cookie) {
        return '';
    }
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (!match || !match[1]) {
        return '';
    }
    try {
        return decodeURIComponent(match[1]);
    } catch {
        return match[1];
    }
}

/**
 * Read the <meta name="csrf-token"> tag (kept in sync on every Inertia SPA navigation).
 */
export function getMetaCsrfToken() {
    if (typeof document === 'undefined') {
        return '';
    }
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

/**
 * Keep <meta name="csrf-token"> synchronized with the latest session CSRF token from Inertia props.
 */
export function syncMetaCsrfToken(token) {
    if (typeof document === 'undefined' || !token) {
        return;
    }
    let meta = document.querySelector('meta[name="csrf-token"]');
    if (!meta) {
        meta = document.createElement('meta');
        meta.setAttribute('name', 'csrf-token');
        document.head.appendChild(meta);
    }
    meta.setAttribute('content', String(token));
}

/**
 * Return the safest CSRF header object for raw fetch() calls.
 * Prefers X-XSRF-TOKEN (always fresh from Laravel's cookie) and falls back to X-CSRF-TOKEN,
 * avoiding the pitfall where a stale X-CSRF-TOKEN overrides a fresh X-XSRF-TOKEN in Laravel.
 */
export function getCsrfHeaders() {
    const xsrf = getXsrfCookieToken();
    if (xsrf) {
        return { 'X-XSRF-TOKEN': xsrf };
    }
    const meta = getMetaCsrfToken();
    return meta ? { 'X-CSRF-TOKEN': meta } : {};
}
