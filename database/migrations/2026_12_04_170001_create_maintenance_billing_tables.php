<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_charge_heads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('code', 32);
            $table->string('calculation_mode', 20)->default('fixed'); // fixed | per_sqft
            $table->unsignedBigInteger('amount_paise'); // Fixed paise or per-sqft rate in paise
            $table->boolean('gst_applicable')->default(false);
            $table->unsignedSmallInteger('gst_rate_bps')->default(0); // e.g. 1800 = 18.00%
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['society_id', 'code']);
        });

        Schema::create('maintenance_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->restrictOnDelete();
            $table->string('invoice_number', 64);
            $table->string('billing_month', 7); // YYYY-MM
            $table->date('period_start');
            $table->date('period_end');
            $table->date('issue_date');
            $table->date('due_date');
            $table->unsignedBigInteger('subtotal_paise')->default(0);
            $table->unsignedBigInteger('tax_paise')->default(0);
            $table->unsignedBigInteger('late_fee_paise')->default(0);
            $table->unsignedBigInteger('discount_paise')->default(0);
            $table->unsignedBigInteger('total_paise')->default(0);
            $table->unsignedBigInteger('paid_paise')->default(0);
            $table->unsignedBigInteger('balance_paise')->default(0);
            $table->string('status', 25)->default('unpaid')->index(); // unpaid | partially_paid | paid | overdue | cancelled
            $table->json('line_items')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['society_id', 'invoice_number']);
            $table->unique(['society_id', 'flat_id', 'billing_month']);
            $table->index(['society_id', 'status']);
        });

        Schema::create('maintenance_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('maintenance_invoices')->restrictOnDelete();
            $table->foreignId('flat_id')->constrained('flats')->restrictOnDelete();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('receipt_number', 64);
            $table->unsignedBigInteger('amount_paise');
            $table->string('payment_method', 30); // upi | netbanking | card | cash | cheque | neft | bank_transfer
            $table->string('payment_channel', 30)->default('offline_desk'); // gateway | offline_desk
            $table->string('verification_status', 25)->default('verified')->index(); // pending | verified | rejected
            $table->string('reference_number', 100)->nullable();
            $table->timestamp('paid_at');
            $table->foreignId('verified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'receipt_number']);
            $table->index(['society_id', 'invoice_id']);
        });

        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('maintenance_invoices')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('maintenance_payments')->nullOnDelete();
            $table->string('gateway', 30)->default('sandbox');
            $table->string('gateway_order_id', 80);
            $table->string('gateway_payment_id', 80)->nullable();
            $table->string('idempotency_key', 100);
            $table->unsignedBigInteger('amount_paise');
            $table->string('status', 25)->default('created')->index(); // created | captured | failed | refunded
            $table->boolean('verified_signature')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'idempotency_key']);
            $table->index(['society_id', 'gateway_order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');
        Schema::dropIfExists('maintenance_payments');
        Schema::dropIfExists('maintenance_invoices');
        Schema::dropIfExists('maintenance_charge_heads');
    }
};
