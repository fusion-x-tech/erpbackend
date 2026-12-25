<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {

        if (!Schema::hasTable('agri_locations')) {
            Schema::create('agri_locations', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_locations_tenant_idx')->constrained('tenants', null, 'agri_locations_tenant_fk')->cascadeOnDelete();
                $t->string('name');
                $t->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $t->decimal('total_feddan', 12, 3)->default(0);
                $t->text('notes')->nullable();
                $t->boolean('active')->default(true);
                $t->softDeletes();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('agri_services')) {
            Schema::create('agri_services', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_services_tenant_idx')->constrained('tenants', null, 'agri_services_tenant_fk')->cascadeOnDelete();
                $t->string('name');
                $t->string('name_ar')->nullable();
                $t->string('code')->unique()->nullable();
                $t->boolean('active')->default(true);
                $t->integer('sort_order')->default(0);
                $t->text('notes')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('agri_contracts')) {
            Schema::create('agri_contracts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_contracts_tenant_idx')->constrained('tenants', null, 'agri_contracts_tenant_fk')->cascadeOnDelete();
                $t->string('contract_number')->unique();
                $t->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
                $t->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives')->nullOnDelete();
                $t->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $t->foreignId('treasury_id')->nullable()->constrained('treasuries')->nullOnDelete();
                $t->foreignId('currency_id')->nullable()->constrained('currencies')->nullOnDelete();
                $t->decimal('budget', 15, 2)->default(0);
                $t->decimal('paid_amount', 15, 2)->default(0);
                $t->decimal('crops_total', 15, 2)->default(0);
                $t->decimal('services_total', 15, 2)->default(0);
                $t->decimal('grand_total', 15, 2)->default(0);
                $t->string('payment_frequency')->default('monthly'); // monthly|quarterly|half_yearly|yearly
                $t->date('start_date')->nullable();
                $t->string('status')->default('active')->index(); // active|cancelled
                $t->text('notes')->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->softDeletes();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('agri_contract_plots')) {
            Schema::create('agri_contract_plots', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_contract_plots_tenant_idx')->constrained('tenants', null, 'agri_contract_plots_tenant_fk')->cascadeOnDelete();
                $t->foreignId('agri_contract_id')->constrained('agri_contracts')->cascadeOnDelete();
                $t->foreignId('agri_location_id')->constrained('agri_locations')->restrictOnDelete();
                $t->string('plot_number');
                $t->decimal('feddan', 12, 3);
                $t->softDeletes();
                $t->timestamps();
                $t->index(['agri_location_id', 'plot_number'], 'agri_plots_loc_num_idx');
                $t->index('agri_contract_id', 'agri_plots_contract_idx');
            });
        }

        if (!Schema::hasTable('agri_contract_crops')) {
            Schema::create('agri_contract_crops', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_contract_crops_tenant_idx')->constrained('tenants', null, 'agri_contract_crops_tenant_fk')->cascadeOnDelete();
                $t->foreignId('agri_contract_id')->constrained('agri_contracts')->cascadeOnDelete();
                $t->foreignId('agri_contract_plot_id')->nullable()->constrained('agri_contract_plots')->cascadeOnDelete();
                $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $t->decimal('feddan', 12, 3);
                $t->decimal('total_price', 15, 2)->default(0);
                $t->text('notes')->nullable();
                $t->softDeletes();
                $t->timestamps();
                $t->index('agri_contract_id', 'agri_crops_contract_idx');
            });
        }

        if (!Schema::hasTable('agri_contract_services')) {
            Schema::create('agri_contract_services', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_contract_services_tenant_idx')->constrained('tenants', null, 'agri_contract_services_tenant_fk')->cascadeOnDelete();
                $t->foreignId('agri_contract_id')->constrained('agri_contracts')->cascadeOnDelete();
                $t->foreignId('agri_service_id')->constrained('agri_services')->restrictOnDelete();
                $t->decimal('price', 15, 2)->default(0);
                $t->text('notes')->nullable();
                $t->softDeletes();
                $t->timestamps();
                $t->index('agri_contract_id', 'agri_svc_contract_idx');
            });
        }

        if (!Schema::hasTable('agri_installments')) {
            Schema::create('agri_installments', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_installments_tenant_idx')->constrained('tenants', null, 'agri_installments_tenant_fk')->cascadeOnDelete();
                $t->foreignId('agri_contract_id')->constrained('agri_contracts')->cascadeOnDelete();
                $t->integer('sequence');
                $t->date('due_date')->nullable();
                $t->decimal('amount', 15, 2);
                $t->decimal('paid_amount', 15, 2)->default(0);
                $t->string('status')->default('pending')->index(); // pending|partial|paid|cancelled
                $t->dateTime('paid_at')->nullable();
                $t->softDeletes();
                $t->timestamps();
                $t->index('agri_contract_id', 'agri_inst_contract_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agri_installments');
        Schema::dropIfExists('agri_contract_services');
        Schema::dropIfExists('agri_contract_crops');
        Schema::dropIfExists('agri_contract_plots');
        Schema::dropIfExists('agri_contracts');
        Schema::dropIfExists('agri_services');
        Schema::dropIfExists('agri_locations');
    }
};
