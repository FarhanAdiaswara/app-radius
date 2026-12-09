<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures Laravel always sees HTTPS when requests arrive through Cloudflare Tunnel
 * or reverse proxies — even if local Caddy/Nginx overwrote X-Forwarded-Proto to "http".
 *
 * Without this, POST/PUT/DELETE Inertia redirects (login, logout, add profile, etc.)
 * would emit `Location: http://...`, which browsers block as Mixed Content until F5 reload.
 */
class TrustCloudflareScheme
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isProxiedHttps($request)) {
            $request->headers->set('X-Forwarded-Proto', 'https');

            // Preserve explicit custom port if any; otherwise default HTTPS to 443
            $rawHost = (string) ($request->header('X-Forwarded-Host') ?: $request->header('Host', ''));
            if (preg_match('/:(\d+)$/', $rawHost, $m) === 1) {
                $request->headers->set('X-Forwarded-Port', $m[1]);
                $request->server->set('SERVER_PORT', (int) $m[1]);
            } elseif ((int) $request->header('X-Forwarded-Port', 0) <= 0 || (int) $request->header('X-Forwarded-Port', 0) === 80) {
                $request->headers->set('X-Forwarded-Port', '443');
                $request->server->set('SERVER_PORT', 443);
            }

            $request->server->set('HTTPS', 'on');
            URL::forceScheme('https');
        } elseif (app()->runningUnitTests()) {
            URL::forceScheme(null);
        }

        return $next($request);
    }

    private function isProxiedHttps(Request $request): bool
    {
        if ($request->isSecure()) {
            return true;
        }

        // Cloudflare Tunnel / Cloudflare Proxy always sends CF-Visitor: {"scheme":"https"}
        // even when local Caddy overwrites X-Forwarded-Proto back to "http"
        $cfVisitor = strtolower((string) $request->header('CF-Visitor', ''));
        if (str_contains($cfVisitor, '"https"')) {
            return true;
        }

        $forwardedProto = strtolower((string) $request->header('X-Forwarded-Proto', ''));
        if ($forwardedProto === 'https') {
            return true;
        }

        if (strtolower((string) $request->header('X-Forwarded-Ssl', '')) === 'on'
            || strtolower((string) $request->header('Front-End-Https', '')) === 'on') {
            return true;
        }

        // If Origin matches https://<current-host>, the browser page is definitely HTTPS
        $host = strtolower($request->getHost());
        $origin = strtolower(trim((string) $request->header('Origin', '')));
        if ($origin !== '' && $host !== '' && str_starts_with($origin, 'https://')) {
            $originHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?? ''));
            if ($originHost === $host) {
                return true;
            }
        }

        // If APP_URL is configured as https://<same-host> (and not localhost), honor it for that domain
        $appUrl = strtolower(trim((string) config('app.url', '')));
        if ($appUrl !== '' && str_starts_with($appUrl, 'https://') && ! in_array($host, ['127.0.0.1', 'localhost'], true)) {
            $appHost = strtolower((string) (parse_url($appUrl, PHP_URL_HOST) ?? ''));
            if ($appHost !== '' && $appHost === $host) {
                return true;
            }
        }

        return false;
    }
}
