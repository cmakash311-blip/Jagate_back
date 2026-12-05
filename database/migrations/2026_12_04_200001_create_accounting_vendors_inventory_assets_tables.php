<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_accounts')) {
            Schema::create('accounting_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('account_type', 20); // asset | liability | equity | income | expense
            $table->bigInteger('opening_balance_paise')->default(0);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'code']);
            $table->index(['society_id', 'account_type']);
            });
        }

        if (! Schema::hasTable('journal_entries')) {
            Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('voucher_number', 40);
            $table->string('voucher_type', 20)->default('journal'); // journal | payment | receipt | contra | expense
            $table->date('entry_date');
            $table->string('narration', 500);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('total_debit_paise');
            $table->unsignedBigInteger('total_credit_paise');
            $table->string('status', 20)->default('posted')->index(); // posted | reversed
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('reversed_entry_id')->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'voucher_number']);
            $table->index(['society_id', 'entry_date', 'status']);
            });
        }

        if (! Schema::hasTable('journal_entry_lines')) {
            Schema::create('journal_entry_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounting_accounts')->cascadeOnDelete();
            $table->unsignedBigInteger('debit_paise')->default(0);
            $table->unsignedBigInteger('credit_paise')->default(0);
            $table->string('line_memo', 250)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'account_id']);
            });
        }

        if (! Schema::hasTable('vendors')) {
            Schema::create('vendors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('vendor_code', 30);
            $table->string('name', 150);
            $table->string('contact_person', 120)->nullable();
            $table->string('phone', 20);
            $table->string('email', 150)->nullable();
            $table->string('category', 30)->default('general');
            $table->string('pan_number', 15)->nullable();
            $table->string('gstin', 20)->nullable();
            $table->unsignedInteger('tds_rate_bps')->default(0);
            $table->string('bank_account_last4', 8)->nullable();
            $table->string('bank_ifsc', 15)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'vendor_code']);
            });
        }

        if (! Schema::hasTable('society_expenses')) {
            Schema::create('society_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignId('expense_account_id')->constrained('accounting_accounts')->cascadeOnDelete();
            $table->foreignId('payment_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
            $table->string('expense_number', 40);
            $table->date('expense_date');
            $table->string('bill_number', 60)->nullable();
            $table->string('description', 400);
            $table->unsignedBigInteger('base_amount_paise');
            $table->unsignedBigInteger('gst_paise')->default(0);
            $table->unsignedBigInteger('tds_paise')->default(0);
            $table->unsignedBigInteger('net_payable_paise');
            $table->string('status', 20)->default('pending')->index(); // pending | approved | paid | rejected
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'expense_number']);
            $table->index(['society_id', 'status']);
            });
        }

        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->string('po_number', 40);
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->unsignedBigInteger('subtotal_paise');
            $table->unsignedBigInteger('gst_paise')->default(0);
            $table->unsignedBigInteger('total_paise');
            $table->string('status', 20)->default('issued')->index(); // draft | issued | received | cancelled
            $table->timestamp('grn_received_at')->nullable();
            $table->string('notes', 400)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['society_id', 'po_number']);
            });
        }

        if (! Schema::hasTable('inventory_items')) {
            Schema::create('inventory_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('sku', 40);
            $table->string('name', 150);
            $table->string('category', 30)->default('other');
            $table->string('unit', 20)->default('pcs');
            $table->integer('current_qty')->default(0);
            $table->unsignedInteger('reorder_level')->default(5);
            $table->unsignedBigInteger('unit_cost_paise')->default(0);
            $table->string('location', 120)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'sku']);
            });
        }

        if (! Schema::hasTable('stock_transactions')) {
            Schema::create('stock_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->string('txn_type', 20); // in | out | adjustment
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('unit_cost_paise')->default(0);
            $table->string('reference_note', 300)->nullable();
            $table->foreignId('performed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('txn_date');
            $table->timestamps();

            $table->index(['society_id', 'inventory_item_id']);
            });
        }

        if (! Schema::hasTable('assets')) {
            Schema::create('assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('asset_code', 40);
            $table->string('name', 150);
            $table->string('category', 30)->default('other');
            $table->string('location', 120)->nullable();
            $table->date('purchase_date')->nullable();
            $table->unsignedBigInteger('purchase_cost_paise')->default(0);
            $table->date('warranty_until')->nullable();
            $table->date('amc_valid_until')->nullable();
            $table->unsignedBigInteger('amc_amount_paise')->default(0);
            $table->date('next_service_date')->nullable();
            $table->string('status', 25)->default('operational')->index(); // operational | under_maintenance | retired
            $table->string('notes', 400)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['society_id', 'asset_code']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
        Schema::dropIfExists('stock_transactions');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('society_expenses');
        Schema::dropIfExists('vendors');
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounting_accounts');
    }
};
