<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resident_pets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->string('name', 100);
            $table->string('species', 30)->default('dog'); // dog | cat | bird | other
            $table->string('breed', 80)->nullable();
            $table->string('color', 40)->nullable();
            $table->date('vaccination_valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 300)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'flat_id']);
        });

        Schema::create('resident_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('auto_approve_deliveries')->default(false);
            $table->boolean('leave_parcels_at_gate')->default(true);
            $table->boolean('quiet_hours_dnd')->default(false);
            $table->string('dnd_start', 5)->nullable(); // HH:MM
            $table->string('dnd_end', 5)->nullable(); // HH:MM
            $table->boolean('allow_intercom_calls')->default(true);
            $table->foreignId('preferred_gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->timestamps();

            $table->unique(['society_id', 'flat_id']);
        });

        Schema::create('move_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->string('request_type', 20); // move_in | move_out
            $table->date('preferred_date');
            $table->string('time_slot', 40)->nullable();
            $table->string('mover_company', 120)->nullable();
            $table->string('vehicle_number', 30)->nullable();
            $table->boolean('lift_required')->default(true);
            $table->unsignedBigInteger('security_deposit_paise')->default(0);
            $table->string('status', 25)->default('pending')->index(); // pending | approved | rejected | completed | cancelled
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_remarks', 400)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'flat_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('move_requests');
        Schema::dropIfExists('resident_preferences');
        Schema::dropIfExists('resident_pets');
    }
};
