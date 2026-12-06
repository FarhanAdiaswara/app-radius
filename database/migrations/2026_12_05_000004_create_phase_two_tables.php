<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotspot_logos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('filename');
            $table->string('path');
            $table->string('mime_type', 64)->nullable();
            $table->unsignedInteger('size_bytes')->default(0);
            $table->boolean('is_default')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('voucher_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->enum('type', ['default', 'thermal', 'small', 'custom'])->default('custom');
            $table->longText('html_content');
            $table->text('css_content')->nullable();
            $table->boolean('is_default')->default(false)->index();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('service_package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('batch_code', 64)->index();
            $table->string('username', 128)->index();
            $table->string('password', 128);
            $table->enum('user_mode', ['vc', 'up'])->default('vc');
            $table->string('profile', 128)->nullable();
            $table->string('validity', 32)->nullable();
            $table->string('time_limit', 32)->nullable();
            $table->string('data_limit', 32)->nullable();
            $table->string('rate_limit', 64)->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->string('comment', 255)->nullable();
            $table->boolean('synced_to_radius')->default(false);
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('voucher_templates');
        Schema::dropIfExists('hotspot_logos');
    }
};
