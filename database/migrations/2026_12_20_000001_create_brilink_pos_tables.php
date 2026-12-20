<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('type', 20);
            $table->bigInteger('balance')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('service_catalogs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->string('category', 30);
            $table->bigInteger('default_admin_bank')->default(0);
            $table->bigInteger('default_admin_agent')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('admin_fee_tiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('service_catalog_id')->constrained('service_catalogs')->cascadeOnDelete();
            $table->bigInteger('min_amount');
            $table->bigInteger('max_amount');
            $table->bigInteger('admin_bank')->default(0);
            $table->bigInteger('admin_agent')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('agent_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('invoice_no', 50)->unique();
            $table->foreignUuid('service_catalog_id')->constrained('service_catalogs');
            $table->string('service_category', 30);
            $table->foreignUuid('source_account_id')->constrained('cash_accounts');
            $table->foreignUuid('payment_account_id')->nullable()->constrained('cash_accounts');
            $table->bigInteger('nominal');
            $table->bigInteger('admin_bank')->default(0);
            $table->bigInteger('admin_agent')->default(0);
            $table->bigInteger('gross_fee')->default(0);
            $table->bigInteger('net_profit')->default(0);
            $table->bigInteger('customer_total')->default(0);
            $table->string('withdraw_fee_mode', 30)->nullable();
            $table->boolean('is_custom_fee')->default(false);
            $table->boolean('is_debt')->default(false);
            $table->boolean('debt_paid')->default(true);
            $table->timestamp('debt_paid_at')->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('reference_no', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('COMPLETED');
            $table->string('void_reason', 255)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamp('transacted_at')->useCurrent()->index();
            $table->timestamps();
        });

        Schema::create('account_mutations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cash_account_id')->constrained('cash_accounts');
            $table->string('direction', 10);
            $table->bigInteger('amount');
            $table->bigInteger('balance_before');
            $table->bigInteger('balance_after');
            $table->string('mutation_type', 30)->index();
            $table->uuid('reference_id')->nullable()->index();
            $table->text('description');
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamp('mutated_at')->useCurrent()->index();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('barcode', 64)->nullable()->unique();
            $table->string('name', 150);
            $table->string('category', 60)->default('Umum');
            $table->bigInteger('hpp')->default(0);
            $table->bigInteger('sell_price')->default(0);
            $table->integer('stock')->default(0);
            $table->integer('min_stock')->default(5);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('type', 20);
            $table->integer('qty_change');
            $table->integer('stock_before');
            $table->integer('stock_after');
            $table->bigInteger('unit_cost')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('physical_sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('invoice_no', 50)->unique();
            $table->foreignUuid('payment_account_id')->nullable()->constrained('cash_accounts');
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('total_hpp')->default(0);
            $table->bigInteger('total_profit')->default(0);
            $table->boolean('is_debt')->default(false);
            $table->boolean('debt_paid')->default(true);
            $table->timestamp('debt_paid_at')->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('status', 20)->default('COMPLETED');
            $table->string('void_reason', 255)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamp('sold_at')->useCurrent()->index();
            $table->timestamps();
        });

        Schema::create('physical_sale_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('physical_sale_id')->constrained('physical_sales')->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products');
            $table->string('product_name', 150);
            $table->integer('qty');
            $table->bigInteger('hpp')->default(0);
            $table->bigInteger('sell_price')->default(0);
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('profit')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('physical_sale_items');
        Schema::dropIfExists('physical_sales');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('products');
        Schema::dropIfExists('account_mutations');
        Schema::dropIfExists('agent_transactions');
        Schema::dropIfExists('admin_fee_tiers');
        Schema::dropIfExists('service_catalogs');
        Schema::dropIfExists('cash_accounts');
    }
};
