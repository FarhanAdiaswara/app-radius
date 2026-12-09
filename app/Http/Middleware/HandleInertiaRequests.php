<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'app' => [
                'name' => config('app.name', 'RadiusOps'),
            ],
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'role' => $user->role,
                    'is_active' => (bool) $user->is_active,
                    'last_login_at' => $user->last_login_at?->toIso8601String(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
            'csrf_token' => fn () => csrf_token(),
            'reverb' => $this->resolveClientReverbConfig($request),
        ];
    }

    /**
     * Resolve browser-facing Reverb WebSocket connection settings.
     *
     * In production behind Caddy/Nginx, Laravel broadcasts internally to 127.0.0.1:8080,
     * while the browser must connect to the public host/port/scheme (which proxies /app -> 127.0.0.1:8080).
     *
     * @return array{enabled: bool, key: mixed, host: string, port: int, scheme: string}
     */
    private function resolveClientReverbConfig(Request $request): array
    {
        $configuredHost = (string) config('broadcasting.connections.reverb.options.host', '127.0.0.1');
        $configuredPort = (int) config('broadcasting.connections.reverb.options.port', 8080);
        $configuredScheme = (string) config('broadcasting.connections.reverb.options.scheme', 'http');

        $isLoopbackConfig = in_array($configuredHost, ['127.0.0.1', 'localhost', '0.0.0.0'], true);
        $requestHost = $request->getHost();
        $isRemoteRequest = ! in_array($requestHost, ['127.0.0.1', 'localhost'], true);

        if ($isLoopbackConfig && ($isRemoteRequest || app()->environment('production'))) {
            $cfVisitor = strtolower((string) $request->header('CF-Visitor', ''));
            $forwardedProto = strtolower((string) $request->header('X-Forwarded-Proto', ''));
            $isSecure = $request->isSecure()
                || $forwardedProto === 'https'
                || str_contains($cfVisitor, '"https"');

            $host = $requestHost;
            $scheme = $isSecure ? 'https' : 'http';

            $rawHostHeader = (string) ($request->header('X-Forwarded-Host') ?: $request->header('Host', ''));
            $forwardedPort = (int) $request->header('X-Forwarded-Port', 0);

            if (preg_match('/:(\d+)$/', $rawHostHeader, $matches) === 1) {
                $port = (int) $matches[1];
            } elseif ($forwardedPort > 0) {
                $port = $forwardedPort;
            } elseif ($isSecure) {
                $port = 443;
            } else {
                $port = (int) $request->getPort() ?: 80;
            }
        } else {
            $host = $configuredHost;
            $port = $configuredPort;
            $scheme = $configuredScheme;
        }

        return [
            'enabled' => config('broadcasting.default') === 'reverb' && ! empty(config('broadcasting.connections.reverb.key')),
            'key' => config('broadcasting.connections.reverb.key'),
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
        ];
    }
}
