<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('society_id')->nullable()->constrained('societies')->nullOnDelete();
            $table->string('device_id', 120);
            $table->string('platform', 20)->default('android'); // android | ios | web
            $table->string('device_name', 120)->nullable();
            $table->string('fcm_token', 512)->nullable();
            $table->string('app_version', 32)->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['user_id', 'device_id']);
            $table->index(['user_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_devices');
    }
};

