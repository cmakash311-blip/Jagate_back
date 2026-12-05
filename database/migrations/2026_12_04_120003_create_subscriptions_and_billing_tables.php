<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 40)->unique();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('monthly_price_paise')->default(0);
            $table->unsignedBigInteger('yearly_price_paise')->default(0);
            $table->unsignedSmallInteger('trial_days')->default(14);
            $table->unsignedInteger('max_flats')->nullable();
            $table->unsignedInteger('max_users')->nullable();
            $table->unsignedInteger('max_storage_mb')->default(500);
            $table->json('modules');
            $table->json('feature_limits')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('billing_cycle', 20)->default('trial'); // free | trial | monthly | yearly
            $table->string('status', 20)->default('trial')->index(); // trial | active | grace | expired | suspended | cancelled
            $table->string('payment_status', 20)->default('trial')->index(); // free | trial | paid | pending | failed | refunded
            $table->string('renewal_status', 20)->default('manual'); // auto | manual | cancelled
            $table->boolean('auto_renew')->default(false);
            $table->unsignedBigInteger('amount_paise')->default(0);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable()->index();
            $table->unsignedSmallInteger('grace_period_days')->default(7);
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('expiry_reminder_sent_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['society_id', 'status']);
        });

        Schema::create('subscription_invoices', function (Blueprint $table): void {
            $table->id();
            $table->string('invoice_number', 50)->unique();
            $table->foreignId('society_id')->constrained('societies')->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->date('billing_period_start');
            $table->date('billing_period_end');
            $table->date('issue_date');
            $table->date('due_date');
            $table->unsignedBigInteger('subtotal_paise');
            $table->unsignedBigInteger('discount_paise')->default(0);
            $table->unsignedInteger('tax_rate_bps')->default(1800);
            $table->unsignedBigInteger('tax_paise')->default(0);
            $table->unsignedBigInteger('total_paise');
            $table->string('currency', 10)->default('INR');
            $table->string('status', 25)->default('issued')->index(); // draft | issued | paid | partially_paid | overdue | void
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['society_id', 'status']);
        });

        Schema::create('subscription_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('payment_reference', 80)->unique();
            $table->foreignId('society_id')->constrained('societies')->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('subscription_invoices')->nullOnDelete();
            $table->unsignedBigInteger('amount_paise');
            $table->string('currency', 10)->default('INR');
            $table->string('payment_method', 30)->default('bank_transfer');
            $table->string('gateway_transaction_id', 120)->nullable();
            $table->string('status', 20)->default('paid')->index(); // pending | paid | failed | refunded
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['society_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscription_invoices');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plans');
    }
};
