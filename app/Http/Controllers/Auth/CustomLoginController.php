<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomLoginController extends Controller
{
    public function showLoginForm(): Response
    {
        return Inertia::render('Auth/CustomLogin');
    }

    /**
     * Authenticate using either email or username and verify is_active on the primary MySQL database.
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ], [
            'login.required' => 'Email atau username wajib diisi.',
            'password.required' => 'Password wajib diisi.',
        ]);

        $loginInput = trim($credentials['login']);
        $ip = (string) $request->ip();
        $accountThrottleKey = 'login:acct:'.Str::transliterate(Str::lower($loginInput).'|'.$ip);
        $ipThrottleKey = 'login:ip:'.$ip;

        // 1. Global per-IP lockout against password spraying / credential stuffing (20 attempts / 5 min)
        if (RateLimiter::tooManyAttempts($ipThrottleKey, 20)) {
            $seconds = RateLimiter::availableIn($ipThrottleKey);

            throw ValidationException::withMessages([
                'login' => "Terlalu banyak percobaan login dari IP ini. Silakan coba lagi dalam {$seconds} detik.",
            ]);
        }

        // 2. Per-account + IP lockout (5 attempts -> progressive cooldown 60s..300s)
        if (RateLimiter::tooManyAttempts($accountThrottleKey, 5)) {
            $seconds = RateLimiter::availableIn($accountThrottleKey);

            throw ValidationException::withMessages([
                'login' => "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik.",
            ]);
        }

        $field = filter_var($loginInput, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        $user = User::query()
            ->where($field, $loginInput)
            ->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            $attempts = RateLimiter::attempts($accountThrottleKey) + 1;
            $decaySeconds = $attempts >= 5 ? 300 : 60;
            RateLimiter::hit($accountThrottleKey, $decaySeconds);
            RateLimiter::hit($ipThrottleKey, 300);

            throw ValidationException::withMessages([
                'login' => 'Email/username atau password tidak sesuai.',
            ]);
        }

        if (! $user->is_active) {
            RateLimiter::hit($accountThrottleKey, 120);
            RateLimiter::hit($ipThrottleKey, 300);

            throw ValidationException::withMessages([
                'login' => 'Akun Anda berstatus nonaktif. Hubungi administrator untuk mengaktifkan kembali akun ini.',
            ]);
        }

        RateLimiter::clear($accountThrottleKey);

        Auth::login($user, (bool) ($credentials['remember'] ?? false));

        $user->forceFill([
            'last_login_at' => now(),
        ])->save();

        $request->session()->regenerate();

        return redirect()
            ->intended(route('radius.sessions'))
            ->with('success', "Selamat datang kembali, {$user->name}!");
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->with('success', 'Anda telah keluar dari sesi.');
    }
}
