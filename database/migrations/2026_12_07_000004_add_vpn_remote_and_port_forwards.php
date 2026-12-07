<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vpn_peers', function (Blueprint $table) {
            if (! Schema::hasColumn('vpn_peers', 'purpose')) {
                $table->string('purpose', 24)->default('radius')->after('router_id')->index(); // 'radius' | 'remote'
            }
        });

        if (! Schema::hasTable('vpn_port_forwards')) {
            Schema::create('vpn_port_forwards', function (Blueprint $table) {
                $table->id();
                $table->foreignId('vpn_hub_id')->constrained('vpn_hubs')->cascadeOnDelete();
                $table->foreignId('vpn_peer_id')->constrained('vpn_peers')->cascadeOnDelete();
                $table->string('label', 80);
                $table->string('service_preset', 24)->default('custom'); // 'winbox' | 'webfig' | 'api' | 'ssh' | 'custom'
                $table->string('protocol', 8)->default('tcp'); // 'tcp' | 'udp'
                $table->unsignedInteger('public_port');
                $table->string('target_ip', 45);
                $table->unsignedInteger('target_port');
                $table->boolean('is_active')->default(true)->index();
                $table->boolean('synced_to_chr')->default(false);
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->unique(['vpn_hub_id', 'protocol', 'public_port'], 'vpn_pf_hub_proto_port_unique');
                $table->index(['vpn_peer_id', 'is_active'], 'vpn_pf_peer_active_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_port_forwards');

        Schema::table('vpn_peers', function (Blueprint $table) {
            if (Schema::hasColumn('vpn_peers', 'purpose')) {
                $table->dropColumn('purpose');
            }
        });
    }
};
