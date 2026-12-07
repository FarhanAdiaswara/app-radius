<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vpn_peers', function (Blueprint $table) {
            if (! Schema::hasColumn('vpn_peers', 'nat_api_enabled')) {
                $table->boolean('nat_api_enabled')->default(true)->after('api_password');
            }
            if (! Schema::hasColumn('vpn_peers', 'nat_api_port')) {
                $table->unsignedInteger('nat_api_port')->nullable()->after('nat_api_enabled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vpn_peers', function (Blueprint $table) {
            if (Schema::hasColumn('vpn_peers', 'nat_api_port')) {
                $table->dropColumn('nat_api_port');
            }
            if (Schema::hasColumn('vpn_peers', 'nat_api_enabled')) {
                $table->dropColumn('nat_api_enabled');
            }
        });
    }
};
