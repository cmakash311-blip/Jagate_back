<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('societies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 180);
            $table->string('code', 32)->unique();
            $table->string('logo_path', 255)->nullable();
            $table->string('address_line_1', 255);
            $table->string('address_line_2', 255)->nullable();
            $table->string('city', 100);
            $table->string('state', 100);
            $table->string('pin_code', 10);
            $table->string('contact_name', 150)->nullable();
            $table->string('contact_phone', 20);
            $table->string('contact_email', 180);
            $table->string('registration_number', 100)->nullable();
            $table->string('pan_number', 20)->nullable();
            $table->string('gst_number', 25)->nullable();
            $table->string('status', 25)->default('trial')->index();
            $table->boolean('is_active')->default(true)->index();
            $table->string('timezone', 64)->default('Asia/Kolkata');
            $table->string('currency', 10)->default('INR');
            $table->string('date_format', 20)->default('d/m/Y');
            $table->unsignedTinyInteger('financial_year_start_month')->default(4);
            $table->string('default_language', 10)->default('en');
            $table->foreignId('primary_admin_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('settings')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->nullable()->constrained('societies')->cascadeOnDelete();
            $table->string('scope', 20)->index(); // platform | society
            $table->string('name', 100);
            $table->string('slug', 80);
            $table->string('description', 255)->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->unique(['scope', 'society_id', 'slug'], 'roles_scope_society_slug_unique');
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 20)->index(); // platform | society
            $table->string('module', 60)->index();
            $table->string('action', 40);
            $table->string('slug', 120)->unique();
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['role_id', 'permission_id']);
        });

        Schema::create('user_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'role_id']);
        });

        Schema::create('user_societies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->string('status', 20)->default('active')->index();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'society_id', 'role_id']);
            $table->index(['society_id', 'status']);
        });

        Schema::create('society_modules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('module_key', 60);
            $table->boolean('is_enabled')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['society_id', 'module_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('society_modules');
        Schema::dropIfExists('user_societies');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('societies');
    }
};
