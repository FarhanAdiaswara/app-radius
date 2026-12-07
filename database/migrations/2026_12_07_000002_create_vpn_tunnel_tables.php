<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vpn_hubs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->default('CHR VPN Hub');
            $table->string('public_host', 255);
            $table->unsignedInteger('api_port')->default(8728);
            $table->string('api_username', 120);
            $table->text('api_password');
            $table->boolean('api_use_ssl')->default(false);

            // Protocol used by this RadiusOps VM to dial the CHR Hub ('wireguard' | 'sstp' | 'l2tp')
            $table->string('vm_protocol', 24)->default('wireguard');

            // Routed VPN subnet & static IPs
            $table->string('subnet', 32)->default('10.99.0.0/24');
            $table->string('hub_vpn_ip', 45)->default('10.99.0.1');
            $table->string('server_vpn_ip', 45)->default('10.99.0.2');

            // WireGuard Hub & VM Server keys
            $table->string('wg_interface', 64)->default('wg-radiusops');
            $table->unsignedInteger('wg_port')->default(51820);
            $table->string('chr_wg_public_key', 128)->nullable();
            $table->text('server_wg_private_key')->nullable();
            $table->string('server_wg_public_key', 128)->nullable();

            // L2TP / SSTP Hub & VM Server credentials
            $table->string('ppp_profile', 64)->default('vpn-radiusops');
            $table->text('l2tp_ipsec_secret')->nullable();
            $table->string('server_ppp_username', 120)->default('radiusops-server');
            $table->text('server_ppp_password')->nullable();

            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('chr_synced_at')->nullable();
            $table->timestamp('vm_connected_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('vpn_peers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vpn_hub_id')->constrained('vpn_hubs')->cascadeOnDelete();
            $table->foreignId('router_id')->nullable()->constrained('routers')->nullOnDelete();
            $table->string('name', 120);
            $table->string('protocol', 24)->default('wireguard'); // 'wireguard' | 'l2tp' | 'sstp'
            $table->string('vpn_ip', 45);

            // WireGuard peer keys
            $table->string('wg_public_key', 128)->nullable();
            $table->text('wg_private_key')->nullable();

            // L2TP / SSTP peer credentials
            $table->string('ppp_username', 120)->nullable();
            $table->text('ppp_password')->nullable();

            // Branch router RADIUS & API metadata
            $table->string('radius_secret', 120)->default('radiusops-vpn');
            $table->string('service_type', 24)->default('both'); // 'hotspot' | 'pppoe' | 'both'
            $table->unsignedInteger('api_port')->default(8728);
            $table->string('api_username', 120)->nullable();
            $table->text('api_password')->nullable();
            $table->unsignedInteger('coa_port')->default(3799);

            $table->boolean('synced_to_chr')->default(false)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['vpn_hub_id', 'vpn_ip']);
            $table->index(['vpn_hub_id', 'protocol']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_peers');
        Schema::dropIfExists('vpn_hubs');
    }
};
