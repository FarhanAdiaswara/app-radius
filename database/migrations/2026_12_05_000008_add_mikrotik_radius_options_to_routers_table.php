<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            if (! Schema::hasColumn('routers', 'configure_mikrotik_radius')) {
                $table->boolean('configure_mikrotik_radius')->default(false)->after('is_active');
            }
            if (! Schema::hasColumn('routers', 'radius_server_ip')) {
                $table->string('radius_server_ip', 128)->nullable()->after('configure_mikrotik_radius');
            }
        });
    }

    public function down(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            $columns = array_filter(
                ['configure_mikrotik_radius', 'radius_server_ip'],
                fn (string $col) => Schema::hasColumn('routers', $col)
            );
            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
