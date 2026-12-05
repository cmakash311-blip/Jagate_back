<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_dispatches')) {
            Schema::create('notification_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 20)->index(); // fcm | whatsapp | sms | email
            $table->string('provider', 40);
            $table->string('recipient_address', 180);
            $table->string('template_code', 60)->nullable();
            $table->string('title', 180)->nullable();
            $table->text('body');
            $table->json('payload_json')->nullable();
            $table->string('provider_message_id', 120)->nullable();
            $table->string('status', 20)->default('sent')->index(); // queued | sent | delivered | failed
            $table->unsignedInteger('attempts')->default(1);
            $table->string('error_message', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['society_id', 'channel', 'status']);
            });
        }

        if (! Schema::hasTable('society_integration_configs')) {
            Schema::create('society_integration_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('channel', 30); // fcm | whatsapp | sms | email | payment_gateway | gate_hardware
            $table->string('provider', 60);
            $table->boolean('is_enabled')->default(false);
            $table->text('encrypted_credentials')->nullable();
            $table->json('public_settings')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'channel']);
            });
        }

        if (! Schema::hasTable('gate_hardware_devices')) {
            Schema::create('gate_hardware_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->string('device_code', 40);
            $table->string('name', 120);
            $table->string('device_type', 30)->default('anpr_camera'); // anpr_camera | boom_barrier | rfid_reader | biometric | intercom
            $table->string('endpoint_url', 255)->nullable();
            $table->string('api_token_hash', 128);
            $table->string('status', 20)->default('online')->index(); // online | offline | disabled
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->json('last_event_payload')->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'device_code']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gate_hardware_devices');
        Schema::dropIfExists('society_integration_configs');
        Schema::dropIfExists('notification_dispatches');
    }
};
