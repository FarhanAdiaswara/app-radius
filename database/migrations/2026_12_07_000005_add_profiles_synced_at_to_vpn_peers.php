<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vpn_peers') && ! Schema::hasColumn('vpn_peers', 'profiles_synced_at')) {
            Schema::table('vpn_peers', function (Blueprint $table) {
                $table->timestamp('profiles_synced_at')->nullable()->after('synced_to_chr');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vpn_peers') && Schema::hasColumn('vpn_peers', 'profiles_synced_at')) {
            Schema::table('vpn_peers', function (Blueprint $table) {
                $table->dropColumn('profiles_synced_at');
            });
        }
    }
};
