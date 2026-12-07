<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Drop unused boilerplate / legacy tables
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('jobs');
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('failed_jobs');

        // Add composite indexes for common filtered + sorted listings
        Schema::table('vouchers', function (Blueprint $table) {
            $table->index(['profile', 'created_at'], 'vouchers_profile_created_idx');
        });

        Schema::table('pppoe_users', function (Blueprint $table) {
            $table->index(['is_active', 'created_at'], 'pppoe_users_active_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex('vouchers_profile_created_idx');
        });

        Schema::table('pppoe_users', function (Blueprint $table) {
            $table->dropIndex('pppoe_users_active_created_idx');
        });
    }
};
