<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->enum('service_type', ['hotspot', 'pppoe'])->default('hotspot');
            $table->string('rate_limit')->nullable();
            $table->string('validity')->nullable();
            $table->string('mikrotik_group')->nullable();
            $table->unsignedSmallInteger('shared_users')->default(1);
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('selling_price', 12, 2)->default(0);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_packages');
    }
};
