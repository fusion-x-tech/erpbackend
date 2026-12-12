<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('purchase_invoices', 'idempotency_key')) {
            Schema::table('purchase_invoices', function (Blueprint $table): void {
                $table->uuid('idempotency_key')->nullable();
            });
        }

        if (Schema::hasColumn('purchase_invoices', 'tenant_id')
            && !collect(Schema::getIndexes('purchase_invoices'))->contains(
                fn (array $index): bool => ($index['columns'] ?? []) === ['tenant_id', 'idempotency_key'] && ($index['unique'] ?? false)
            )) {
            Schema::table('purchase_invoices', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'idempotency_key'], 'purchase_invoice_tenant_idempotency_unique');
            });
        }

        Schema::table('products', function (Blueprint $table): void {
            if (!Schema::hasColumn('products', 'auto_created')) {
                $table->boolean('auto_created')->default(false);
            }
            if (!Schema::hasColumn('products', 'created_from_purchase_invoice_id')) {
                $table->foreignId('created_from_purchase_invoice_id')->nullable()
                    ->constrained('purchase_invoices')->nullOnDelete();
            }
        });

        if (!Schema::hasTable('product_supplier')) {
            Schema::create('product_supplier', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['tenant_id', 'product_id', 'supplier_id'], 'product_supplier_tenant_product_supplier_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_supplier');

        if (Schema::hasColumn('products', 'created_from_purchase_invoice_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('created_from_purchase_invoice_id');
            });
        }
        if (Schema::hasColumn('products', 'auto_created')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('auto_created');
            });
        }

        if (Schema::hasColumn('purchase_invoices', 'idempotency_key')) {
            if (collect(Schema::getIndexes('purchase_invoices'))->contains(
                fn (array $index): bool => ($index['name'] ?? '') === 'purchase_invoice_tenant_idempotency_unique'
            )) {
                Schema::table('purchase_invoices', function (Blueprint $table): void {
                    $table->dropUnique('purchase_invoice_tenant_idempotency_unique');
                });
            }
            Schema::table('purchase_invoices', function (Blueprint $table): void {
                $table->dropColumn('idempotency_key');
            });
        }
    }
};
