<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_packages', function (Blueprint $table) {
            $table->string('rate_limit', 160)->nullable()->change();

            if (! Schema::hasColumn('service_packages', 'add_mac_cookie')) {
                $table->boolean('add_mac_cookie')->default(false)->after('shared_users');
            }
            if (! Schema::hasColumn('service_packages', 'mac_cookie_timeout')) {
                $table->string('mac_cookie_timeout', 32)->nullable()->after('add_mac_cookie');
            }
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('rate_limit', 160)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('service_packages', function (Blueprint $table) {
            if (Schema::hasColumn('service_packages', 'mac_cookie_timeout')) {
                $table->dropColumn('mac_cookie_timeout');
            }
            if (Schema::hasColumn('service_packages', 'add_mac_cookie')) {
                $table->dropColumn('add_mac_cookie');
            }
        });
    }
};
