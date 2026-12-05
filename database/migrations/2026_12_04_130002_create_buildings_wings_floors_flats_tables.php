<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buildings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('code', 32);
            $table->string('type', 30)->default('building'); // building | tower | block | phase
            $table->unsignedSmallInteger('total_floors')->default(1);
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'code']);
            $table->index(['society_id', 'is_active']);
        });

        Schema::create('wings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('code', 32);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['building_id', 'code']);
            $table->index(['society_id', 'building_id']);
        });

        Schema::create('floors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->foreignId('wing_id')->nullable()->constrained('wings')->nullOnDelete();
            $table->integer('floor_number');
            $table->string('label', 60);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['society_id', 'building_id', 'floor_number']);
        });

        Schema::create('flats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->restrictOnDelete();
            $table->foreignId('wing_id')->nullable()->constrained('wings')->nullOnDelete();
            $table->foreignId('floor_id')->nullable()->constrained('floors')->nullOnDelete();
            $table->string('flat_number', 40);
            $table->string('flat_type', 40)->default('2BHK');
            $table->decimal('carpet_area_sqft', 10, 2)->nullable();
            $table->decimal('built_up_area_sqft', 10, 2)->nullable();
            $table->string('flat_status', 30)->default('active')->index(); // active | inactive | under_maintenance
            $table->string('occupancy_status', 30)->default('vacant')->index(); // vacant | owner_occupied | tenant_occupied | locked
            $table->string('parking_allocation', 120)->nullable();
            $table->unsignedTinyInteger('parking_slots_count')->default(0);
            $table->string('ownership_type', 30)->default('freehold'); // freehold | leasehold | co_operative
            $table->string('intercom_extension', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'building_id', 'wing_id', 'flat_number'], 'flats_unique_unit');
            $table->index(['society_id', 'occupancy_status']);
        });

        Schema::create('flat_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->string('event_type', 50)->index(); // owner_added | ownership_transferred | tenant_moved_in | tenant_moved_out | status_changed
            $table->string('occupant_type', 30)->nullable(); // owner | tenant
            $table->string('occupant_name', 150)->nullable();
            $table->string('occupant_phone', 20)->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['society_id', 'flat_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flat_histories');
        Schema::dropIfExists('flats');
        Schema::dropIfExists('floors');
        Schema::dropIfExists('wings');
        Schema::dropIfExists('buildings');
    }
};
