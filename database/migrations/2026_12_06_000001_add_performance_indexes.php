<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->index('profile', 'vouchers_profile_idx');
            $table->index('synced_to_radius', 'vouchers_synced_idx');
            $table->index('comment', 'vouchers_comment_idx');
            $table->index(['batch_code', 'created_at'], 'vouchers_batch_created_idx');
        });

        Schema::table('pppoe_users', function (Blueprint $table) {
            $table->index('profile', 'pppoe_users_profile_idx');
            $table->index('synced_to_radius', 'pppoe_users_synced_idx');
        });

        Schema::table('service_packages', function (Blueprint $table) {
            $table->index(['service_type', 'is_active'], 'service_packages_type_active_idx');
            $table->index('mikrotik_group', 'service_packages_mt_group_idx');
        });

        Schema::table('routers', function (Blueprint $table) {
            $table->index('host', 'routers_host_idx');
            $table->index(['is_active', 'service_type'], 'routers_active_type_idx');
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex('vouchers_profile_idx');
            $table->dropIndex('vouchers_synced_idx');
            $table->dropIndex('vouchers_comment_idx');
            $table->dropIndex('vouchers_batch_created_idx');
        });

        Schema::table('pppoe_users', function (Blueprint $table) {
            $table->dropIndex('pppoe_users_profile_idx');
            $table->dropIndex('pppoe_users_synced_idx');
        });

        Schema::table('service_packages', function (Blueprint $table) {
            $table->dropIndex('service_packages_type_active_idx');
            $table->dropIndex('service_packages_mt_group_idx');
        });

        Schema::table('routers', function (Blueprint $table) {
            $table->dropIndex('routers_host_idx');
            $table->dropIndex('routers_active_type_idx');
        });
    }
};
