<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('residents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->restrictOnDelete();
            $table->string('resident_type', 30)->index(); // owner | co_owner | tenant | family_member
            $table->string('name', 150);
            $table->string('mobile', 20)->index();
            $table->string('email', 180)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 20)->nullable();
            $table->string('relationship_with_flat', 40)->default('owner');
            $table->date('move_in_date')->nullable();
            $table->date('move_out_date')->nullable();
            $table->string('verification_status', 30)->default('pending')->index(); // pending | verified | rejected
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('account_status', 30)->default('active')->index(); // active | inactive | moved_out
            $table->boolean('is_primary_contact')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'flat_id', 'account_status']);
            $table->index(['society_id', 'mobile']);
        });

        Schema::create('family_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('primary_resident_id')->constrained('residents')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 150);
            $table->string('relationship', 50); // spouse | child | parent | sibling | other
            $table->string('mobile', 20)->nullable();
            $table->string('email', 180)->nullable();
            $table->boolean('can_invite_visitors')->default(true);
            $table->boolean('can_approve_visitors')->default(true);
            $table->boolean('can_manage_vehicles')->default(false);
            $table->boolean('can_view_maintenance')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'flat_id']);
        });

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->restrictOnDelete();
            $table->foreignId('owner_resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->foreignId('resident_id')->constrained('residents')->cascadeOnDelete();
            $table->string('agreement_number', 80)->nullable();
            $table->unsignedBigInteger('monthly_rent_paise')->default(0);
            $table->unsignedBigInteger('security_deposit_paise')->default(0);
            $table->date('lease_start_date');
            $table->date('lease_end_date')->nullable();
            $table->date('actual_move_out_date')->nullable();
            $table->string('approval_status', 30)->default('pending')->index(); // pending | approved | rejected | moved_out
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('police_verification_status', 30)->default('pending');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'flat_id', 'approval_status']);
        });

        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->cascadeOnDelete();
            $table->foreignId('resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->foreignId('family_member_id')->nullable()->constrained('family_members')->nullOnDelete();
            $table->string('vehicle_number', 30);
            $table->string('vehicle_type', 30)->default('car'); // two_wheeler | car | ev | bicycle | commercial
            $table->string('make_model', 100)->nullable();
            $table->string('color', 40)->nullable();
            $table->string('parking_slot', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'vehicle_number']);
            $table->index(['society_id', 'flat_id']);
        });

        Schema::create('society_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('owner_type', 60); // tenant | resident | flat | society
            $table->unsignedBigInteger('owner_id');
            $table->string('document_type', 60); // rent_agreement | police_verification | id_proof | ownership_deed
            $table->string('title', 180);
            $table->string('file_path', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'owner_type', 'owner_id']);
        });

        Schema::create('bulk_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('import_type', 30); // flats | residents | vehicles
            $table->string('original_filename', 255);
            $table->string('status', 30)->default('completed'); // completed | completed_with_errors | failed
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('success_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->json('error_report')->nullable();
            $table->timestamps();

            $table->index(['society_id', 'import_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_imports');
        Schema::dropIfExists('society_documents');
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('tenants');
        Schema::dropIfExists('family_members');
        Schema::dropIfExists('residents');
    }
};
