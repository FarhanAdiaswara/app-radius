<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('routers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('host');
            $table->unsignedInteger('port')->default(8728);
            $table->string('username');
            $table->text('password');
            $table->unsignedSmallInteger('timeout')->default(5);
            $table->boolean('use_ssl')->default(false);
            $table->string('radius_secret')->nullable();
            $table->unsignedInteger('coa_port')->default(3799);
            $table->enum('service_type', ['hotspot', 'pppoe', 'both'])->default('both');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routers');
    }
};
