<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('parking_slots')) {
            Schema::create('parking_slots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
            $table->string('slot_code', 30);
            $table->string('slot_type', 20)->default('covered'); // covered | open | ev | visitor | two_wheeler
            $table->string('vehicle_type', 20)->default('car'); // car | two_wheeler | ev | any
            $table->string('status', 20)->default('available')->index(); // available | occupied | maintenance
            $table->boolean('is_visitor_slot')->default(false);
            $table->string('notes', 300)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'slot_code']);
            $table->index(['society_id', 'status']);
            });
        }

        if (! Schema::hasTable('parking_allocations')) {
            Schema::create('parking_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('parking_slot_id')->constrained('parking_slots')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->foreignId('resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->string('allocation_type', 20)->default('permanent'); // permanent | temporary | visitor
            $table->timestamp('allocated_from');
            $table->timestamp('allocated_until')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | released
            $table->foreignId('allocated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->string('notes', 300)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'parking_slot_id', 'status']);
            $table->index(['society_id', 'flat_id']);
            });
        }

        if (! Schema::hasTable('staff_members')) {
            Schema::create('staff_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('employee_code', 30);
            $table->string('name', 150);
            $table->string('phone', 20);
            $table->string('role_type', 30)->default('housekeeping'); // guard | supervisor | housekeeping | maintenance | plumber | electrician | manager | other
            $table->string('shift_type', 20)->default('morning'); // morning | evening | night | rotational
            $table->string('daily_start_time', 10)->nullable();
            $table->string('daily_end_time', 10)->nullable();
            $table->unsignedBigInteger('monthly_salary_paise')->default(0);
            $table->date('joining_date')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | on_leave | inactive
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'employee_code']);
            $table->index(['society_id', 'role_type', 'status']);
            });
        }

        if (! Schema::hasTable('staff_attendances')) {
            Schema::create('staff_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('staff_member_id')->constrained('staff_members')->cascadeOnDelete();
            $table->date('attendance_date');
            $table->string('shift_name', 20)->default('morning'); // morning | evening | night
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->string('status', 20)->default('present')->index(); // present | absent | half_day | on_leave
            $table->foreignId('marked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remarks', 300)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'attendance_date', 'staff_member_id'], 'sa_soc_date_staff_idx');
            });
        }

        if (! Schema::hasTable('staff_leaves')) {
            Schema::create('staff_leaves', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('staff_member_id')->constrained('staff_members')->cascadeOnDelete();
            $table->string('leave_type', 20)->default('casual'); // casual | sick | earned | unpaid
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 400);
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('remarks', 300)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'staff_member_id', 'status']);
            });
        }

        if (! Schema::hasTable('facilities')) {
            Schema::create('facilities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('facility_type', 30)->default('clubhouse'); // clubhouse | banquet_hall | gym | swimming_pool | tennis_court | badminton_court | guest_room | theatre | other
            $table->string('location', 150)->nullable();
            $table->unsignedInteger('capacity')->default(20);
            $table->unsignedBigInteger('booking_fee_paise')->default(0);
            $table->unsignedBigInteger('security_deposit_paise')->default(0);
            $table->boolean('requires_approval')->default(true);
            $table->string('open_time', 10)->default('06:00');
            $table->string('close_time', 10)->default('22:00');
            $table->text('rules')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('facility_bookings')) {
            Schema::create('facility_bookings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('facility_id')->constrained('facilities')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->foreignId('booked_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('booking_code', 40);
            $table->date('booking_date');
            $table->string('start_time', 10);
            $table->string('end_time', 10);
            $table->unsignedInteger('guests_count')->default(1);
            $table->unsignedBigInteger('fee_paise')->default(0);
            $table->string('purpose', 300)->nullable();
            $table->string('status', 20)->default('pending')->index(); // pending | confirmed | cancelled | rejected | completed
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_remarks', 300)->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'booking_code']);
            $table->index(['society_id', 'facility_id', 'booking_date', 'status'], 'fb_soc_fac_date_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('facility_bookings');
        Schema::dropIfExists('facilities');
        Schema::dropIfExists('staff_leaves');
        Schema::dropIfExists('staff_attendances');
        Schema::dropIfExists('staff_members');
        Schema::dropIfExists('parking_allocations');
        Schema::dropIfExists('parking_slots');
    }
};
