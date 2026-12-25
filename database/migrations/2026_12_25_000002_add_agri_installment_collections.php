<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('agri_installment_payments')) {
            Schema::create('agri_installment_payments', function (Blueprint $t) {
                $t->id();
                $t->foreignId('tenant_id')->nullable()->index('agri_installment_payments_tenant_idx')->constrained('tenants', null, 'agri_installment_payments_tenant_fk')->cascadeOnDelete();
                $t->foreignId('agri_contract_id')->constrained('agri_contracts')->cascadeOnDelete();
                $t->foreignId('agri_installment_id')->constrained('agri_installments')->cascadeOnDelete();
                $t->decimal('amount', 15, 2);
                $t->dateTime('paid_at')->nullable();
                $t->string('method')->nullable();
                $t->text('notes')->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->softDeletes();
                $t->timestamps();
                $t->index('agri_installment_id', 'agri_pay_inst_idx');
                $t->index('agri_contract_id', 'agri_pay_contract_idx');
            });
        }

        Schema::table('agri_installments', function (Blueprint $t) {
            if (!Schema::hasColumn('agri_installments', 'is_extension')) {
                $t->boolean('is_extension')->default(false)->after('status');
            }
            if (!Schema::hasColumn('agri_installments', 'promised_at')) {
                $t->dateTime('promised_at')->nullable()->after('paid_at');
            }
            if (!Schema::hasColumn('agri_installments', 'note')) {
                $t->text('note')->nullable()->after('promised_at');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agri_installment_payments');
        Schema::table('agri_installments', function (Blueprint $t) {
            foreach (['is_extension', 'promised_at', 'note'] as $col) {
                if (Schema::hasColumn('agri_installments', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
