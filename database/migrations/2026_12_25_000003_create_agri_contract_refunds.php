<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agri_contract_refunds')) {
            return;
        }

        Schema::create('agri_contract_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index('agri_contract_refunds_tenant_idx')
                ->constrained('tenants', null, 'agri_contract_refunds_tenant_fk')->cascadeOnDelete();
            $table->foreignId('agri_contract_id')->constrained('agri_contracts')->cascadeOnDelete();
            $table->foreignId('treasury_id')->constrained('treasuries')->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->dateTime('refunded_at');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['agri_contract_id', 'refunded_at'], 'agri_refund_contract_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agri_contract_refunds');
    }
};
