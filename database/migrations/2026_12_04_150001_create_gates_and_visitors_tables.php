<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('code', 24);
            $table->string('gate_type', 24)->default('main'); // main | service | pedestrian | vehicle
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['society_id', 'code']);
        });

        Schema::create('visitors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('phone', 20)->index();
            $table->string('visitor_type', 30)->default('guest'); // guest | delivery | cab | service | vendor | other
            $table->string('company_name', 120)->nullable();
            $table->string('vehicle_number', 30)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('id_proof_type', 40)->nullable();
            $table->string('id_proof_last4', 10)->nullable();
            $table->boolean('is_blacklisted')->default(false)->index();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'phone']);
        });

        Schema::create('visitor_passes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('visitor_name', 150);
            $table->string('visitor_phone', 20)->nullable();
            $table->string('visitor_type', 30)->default('guest');
            $table->string('pass_code', 12)->index();
            $table->string('qr_token', 64);
            $table->string('pass_kind', 20)->default('single_use'); // single_use | recurring | group
            $table->unsignedInteger('max_uses')->default(1);
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('valid_from');
            $table->timestamp('valid_until');
            $table->string('status', 20)->default('active')->index(); // active | used | expired | cancelled
            $table->timestamps();

            $table->unique(['society_id', 'qr_token']);
            $table->index(['society_id', 'pass_code', 'status']);
        });

        Schema::create('visitor_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->foreignId('visitor_id')->constrained('visitors')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('guard_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('pass_id')->nullable()->constrained('visitor_passes')->nullOnDelete();
            $table->string('visitor_type', 30)->default('guest');
            $table->string('purpose', 200)->nullable();
            $table->string('vehicle_number', 30)->nullable();
            $table->unsignedTinyInteger('guest_count')->default(1);
            $table->string('entry_mode', 25)->default('walk_in'); // walk_in | qr_pass | pre_approved | offline_sync
            $table->string('approval_status', 25)->default('pending')->index(); // pending | approved | rejected | auto_approved
            $table->string('status', 25)->default('pending_approval')->index(); // pending_approval | inside | exited | rejected | cancelled
            $table->timestamp('overstay_alert_at')->nullable();
            $table->timestamp('entered_at')->nullable();
            $table->timestamp('exited_at')->nullable();
            $table->string('client_offline_id', 80)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'status']);
            $table->index(['society_id', 'flat_id', 'status']);
            $table->unique(['society_id', 'client_offline_id']);
        });

        Schema::create('visitor_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('visitor_entry_id')->constrained('visitor_entries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('decision', 20); // approved | rejected
            $table->string('decision_channel', 30)->default('mobile_app'); // mobile_app | web | guard_override
            $table->string('remarks', 300)->nullable();
            $table->timestamp('decided_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['society_id', 'visitor_entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_approvals');
        Schema::dropIfExists('visitor_entries');
        Schema::dropIfExists('visitor_passes');
        Schema::dropIfExists('visitors');
        Schema::dropIfExists('gates');
    }
};
