<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone', 20)->nullable()->unique()->after('email');
            $table->string('user_type', 20)->default('society')->index()->after('phone');
            $table->boolean('is_active')->default(true)->index()->after('user_type');
            $table->boolean('otp_enabled')->default(false)->after('is_active');
            $table->timestamp('password_changed_at')->nullable()->after('password');
            $table->timestamp('last_login_at')->nullable()->after('remember_token');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropSoftDeletes();
            $table->dropColumn([
                'phone',
                'user_type',
                'is_active',
                'otp_enabled',
                'password_changed_at',
                'last_login_at',
                'last_login_ip',
            ]);
        });
    }
};
