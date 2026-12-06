<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\VoucherTemplate;
use App\Services\VoucherTemplatePresets;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Active default administrator account (login via email or username)
        User::updateOrCreate(
            ['username' => 'admin'],
            [
                'name' => 'Administrator',
                'email' => 'admin@radius.local',
                'password' => Hash::make('password123'),
                'role' => 'admin',
                'is_active' => true,
            ]
        );

        // Sample inactive account to verify active-status enforcement during login
        User::updateOrCreate(
            ['username' => 'suspended'],
            [
                'name' => 'Suspended Operator',
                'email' => 'suspended@radius.local',
                'password' => Hash::make('password123'),
                'role' => 'operator',
                'is_active' => false,
            ]
        );

        // Sample MikroTik Router / NAS record
        Router::updateOrCreate(
            ['name' => 'Core MikroTik NAS-01'],
            [
                'host' => '192.168.88.1',
                'port' => 8728,
                'username' => 'admin',
                'password' => 'admin',
                'timeout' => 5,
                'use_ssl' => false,
                'radius_secret' => 'testing123',
                'coa_port' => 3799,
                'service_type' => 'both',
                'description' => 'Router contoh — ubah IP/Port/Credential sesuai MikroTik Anda.',
                'is_active' => true,
            ]
        );

        // Sample Service Packages (Hotspot & PPPoE)
        ServicePackage::updateOrCreate(
            ['code' => 'HS-1D-5M'],
            [
                'name' => 'Hotspot 1 Hari 5 Mbps',
                'service_type' => 'hotspot',
                'rate_limit' => '5M/5M',
                'validity' => '1d',
                'mikrotik_group' => 'hotspot-5m',
                'shared_users' => 1,
                'price' => 3000,
                'selling_price' => 5000,
                'description' => 'Voucher Hotspot 24 jam kecepatan 5 Mbps.',
                'is_active' => true,
            ]
        );

        ServicePackage::updateOrCreate(
            ['code' => 'PPP-30D-20M'],
            [
                'name' => 'PPPoE Rumahan 20 Mbps',
                'service_type' => 'pppoe',
                'rate_limit' => '20M/20M',
                'validity' => '30d',
                'mikrotik_group' => 'pppoe-20m',
                'shared_users' => 1,
                'price' => 150000,
                'selling_price' => 175000,
                'description' => 'Paket langganan PPPoE bulanan 20 Mbps.',
                'is_active' => true,
            ]
        );

        // Default Hotspot Branding Settings
        foreach ([
            'hotspot_name' => 'HANS NETWORK',
            'dns_name' => 'hansnetwork.net',
            'currency' => 'Rp',
            'wifi_ssid' => 'HANS NETWORK',
        ] as $key => $value) {
            AppSetting::firstOrCreate(['key' => $key], ['value' => $value]);
        }

        // Seed 3 Built-in Mikhmon-style Voucher Templates (Default, Thermal, Small)
        foreach (VoucherTemplatePresets::all() as $preset) {
            VoucherTemplate::firstOrCreate(
                ['slug' => $preset['slug']],
                $preset
            );
        }
    }
}
