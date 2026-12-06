<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\VoucherTemplate;
use App\Services\VoucherTemplatePresets;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateAdminAccount extends Command
{
    protected $signature = 'radius:create-admin
        {--name= : Nama lengkap administrator}
        {--username= : Username untuk login}
        {--email= : Alamat email administrator}
        {--password= : Password administrator (disarankan pakai prompt interaktif atau --password-stdin)}
        {--password-stdin : Baca password dari STDIN agar tidak tampil di process list}
        {--seed-defaults : Seed template voucher bawaan dan pengaturan branding dasar jika belum ada}';

    protected $description = 'Buat akun Administrator RadiusOps via terminal agar langsung siap login di browser';

    public function handle(): int
    {
        if ($this->option('seed-defaults')) {
            $this->seedEssentialDefaults();
        }

        $this->newLine();
        $this->components->info('Pembuatan Akun Administrator Panel RadiusOps');

        $name = trim((string) ($this->option('name') ?? ''));
        if ($name === '') {
            $name = trim((string) $this->ask('Nama Lengkap', 'Administrator'));
        }

        $username = trim((string) ($this->option('username') ?? ''));
        while ($username === '' || ! preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username) || User::where('username', $username)->exists()) {
            if ($username !== '') {
                if (! preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
                    $this->error('Username harus 3–50 karakter dan hanya boleh huruf, angka, titik, garis bawah, atau strip.');
                } elseif (User::where('username', $username)->exists()) {
                    $this->error("Username \"{$username}\" sudah terdaftar. Gunakan username lain.");
                }

                if ($this->option('username') !== null && ! $this->input->isInteractive()) {
                    return self::FAILURE;
                }
            }

            $username = trim((string) $this->ask('Username Login', 'admin'));
        }

        $email = trim((string) ($this->option('email') ?? ''));
        while ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || User::where('email', $email)->exists()) {
            if ($email !== '') {
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $this->error('Format email tidak valid.');
                } elseif (User::where('email', $email)->exists()) {
                    $this->error("Email \"{$email}\" sudah terdaftar. Gunakan email lain.");
                }

                if ($this->option('email') !== null && ! $this->input->isInteractive()) {
                    return self::FAILURE;
                }
            }

            $email = trim((string) $this->ask('Email Admin', $username.'@radius.local'));
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $validator = Validator::make([
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:users,username'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::create([
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'admin',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->newLine();
        $this->components->info('Akun Administrator berhasil dibuat!');
        $this->table(
            ['Field', 'Value'],
            [
                ['Nama', $user->name],
                ['Username', $user->username],
                ['Email', $user->email],
                ['Role', $user->role],
                ['Panel URL', rtrim((string) config('app.url'), '/').'/login'],
            ]
        );

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        if ($this->option('password-stdin')) {
            $raw = stream_get_contents(STDIN);
            $password = rtrim((string) $raw, "\r\n");

            if (strlen($password) < 8) {
                $this->error('Password minimal 8 karakter.');

                return null;
            }

            return $password;
        }

        $optPassword = $this->option('password');
        if ($optPassword !== null && $optPassword !== '') {
            if (strlen((string) $optPassword) < 8) {
                $this->error('Password minimal 8 karakter.');

                return null;
            }

            return (string) $optPassword;
        }

        while (true) {
            $password = (string) $this->secret('Password (minimal 8 karakter)');
            if (strlen($password) < 8) {
                $this->error('Password minimal 8 karakter.');

                continue;
            }

            $confirm = (string) $this->secret('Konfirmasi Password');
            if ($password !== $confirm) {
                $this->error('Konfirmasi password tidak cocok. Silakan ulangi.');

                continue;
            }

            return $password;
        }
    }

    private function seedEssentialDefaults(): void
    {
        foreach ([
            'hotspot_name' => 'RadiusOps Hotspot',
            'dns_name' => 'hotspot.local',
            'currency' => 'Rp',
            'wifi_ssid' => 'RadiusOps WiFi',
        ] as $key => $value) {
            AppSetting::firstOrCreate(['key' => $key], ['value' => $value]);
        }

        foreach (VoucherTemplatePresets::all() as $preset) {
            VoucherTemplate::firstOrCreate(
                ['slug' => $preset['slug']],
                $preset
            );
        }

        $this->components->info('Template voucher default & branding dasar berhasil disiapkan.');
    }
}
