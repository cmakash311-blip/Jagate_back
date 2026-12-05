<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->foreignId('logged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('courier_company', 100);
            $table->string('tracking_reference', 80)->nullable();
            $table->string('delivery_agent_name', 120);
            $table->string('delivery_agent_phone', 20)->nullable();
            $table->string('package_type', 30)->default('parcel'); // parcel | food | grocery | medicine | document | other
            $table->string('status', 30)->default('at_gate')->index(); // at_gate | delivered_to_flat | collected_at_gate | returned
            $table->boolean('leave_at_gate')->default(false);
            $table->timestamp('received_at');
            $table->timestamp('collected_at')->nullable();
            $table->string('collected_by_name', 120)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'flat_id', 'status']);
        });

        Schema::create('domestic_workers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('phone', 20);
            $table->string('category', 40); // maid | cook | driver | nanny | gardener | milkman | cleaner | other
            $table->string('photo_path', 255)->nullable();
            $table->string('pass_code', 12);
            $table->string('qr_token', 64);
            $table->json('assigned_flat_ids')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'pass_code']);
            $table->unique(['society_id', 'qr_token']);
            $table->index(['society_id', 'category']);
        });

        Schema::create('domestic_worker_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('domestic_worker_id')->constrained('domestic_workers')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->foreignId('guard_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();
            $table->string('status', 20)->default('inside')->index(); // inside | exited
            $table->timestamps();

            $table->index(['society_id', 'status']);
            $table->index(['society_id', 'domestic_worker_id']);
        });

        Schema::create('vehicle_gate_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('vehicle_number', 30)->index();
            $table->string('vehicle_type', 30)->default('car');
            $table->string('driver_type', 20)->default('visitor'); // resident | visitor | delivery | cab
            $table->string('status', 20)->default('inside')->index(); // inside | exited
            $table->timestamp('entered_at');
            $table->timestamp('exited_at')->nullable();
            $table->foreignId('logged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 300)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'status']);
        });

        Schema::create('guard_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained('gates')->nullOnDelete();
            $table->foreignId('guard_user_id')->constrained('users')->cascadeOnDelete();
            $table->date('shift_date');
            $table->string('shift_name', 20)->default('morning'); // morning | evening | night
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | completed
            $table->string('handover_notes', 1000)->nullable();
            $table->unsignedInteger('incidents_count')->default(0);
            $table->timestamps();

            $table->index(['society_id', 'status']);
            $table->index(['society_id', 'guard_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guard_shifts');
        Schema::dropIfExists('vehicle_gate_logs');
        Schema::dropIfExists('domestic_worker_attendances');
        Schema::dropIfExists('domestic_workers');
        Schema::dropIfExists('deliveries');
    }
};
