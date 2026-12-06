<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_packages', function (Blueprint $table) {
            if (! Schema::hasColumn('service_packages', 'local_address')) {
                $table->string('local_address', 64)->nullable()->after('mikrotik_group');
            }
            if (! Schema::hasColumn('service_packages', 'remote_pool')) {
                $table->string('remote_pool', 64)->nullable()->after('local_address');
            }
        });

        if (! Schema::hasTable('pppoe_users')) {
            Schema::create('pppoe_users', function (Blueprint $table) {
                $table->id();
                $table->foreignId('service_package_id')->nullable()->constrained()->nullOnDelete();
                $table->string('customer_name', 150);
                $table->string('username', 120)->unique();
                $table->string('password', 120);
                $table->string('profile', 120)->nullable();
                $table->string('static_ip', 64)->nullable();
                $table->string('caller_id', 64)->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->boolean('synced_to_radius')->default(false);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pppoe_users');

        Schema::table('service_packages', function (Blueprint $table) {
            if (Schema::hasColumn('service_packages', 'remote_pool')) {
                $table->dropColumn('remote_pool');
            }
            if (Schema::hasColumn('service_packages', 'local_address')) {
                $table->dropColumn('local_address');
            }
        });
    }
};
