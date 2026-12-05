<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('web_push_subscriptions')) {
            Schema::create('web_push_subscriptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('society_id')->nullable()->constrained('societies')->cascadeOnDelete();
                $table->string('endpoint', 1000);
                $table->string('endpoint_hash', 64)->unique();
                $table->string('public_key', 255);
                $table->string('auth_token', 255);
                $table->string('content_encoding', 30)->default('aes128gcm');
                $table->string('user_agent', 255)->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('last_pushed_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'is_active']);
                $table->index(['society_id', 'is_active']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_subscriptions');
    }
};
