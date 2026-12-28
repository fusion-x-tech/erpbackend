<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // رقم العقد فريد داخل الشركة، مش على النظام كله
        if (!$this->hasIndex('agri_contracts', 'agri_contracts_tenant_number_unique')) {
            Schema::table('agri_contracts', fn (Blueprint $t) => $t->unique(['tenant_id', 'contract_number'], 'agri_contracts_tenant_number_unique'));
        }
        if ($this->hasIndex('agri_contracts', 'agri_contracts_contract_number_unique')) {
            Schema::table('agri_contracts', fn (Blueprint $t) => $t->dropUnique('agri_contracts_contract_number_unique'));
        }

        Schema::table('agri_contracts', function (Blueprint $t) {
            $t->boolean('refund_closes_contract')->default(false);
            $t->string('refund_reason', 500)->nullable();
        });

        Schema::create('agri_refund_installments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->nullable()->constrained('tenants', null, 'agri_refund_inst_tenant_fk')->cascadeOnDelete();
            $t->foreignId('agri_contract_id')->constrained('agri_contracts', null, 'agri_refund_inst_contract_fk')->cascadeOnDelete();
            $t->unsignedInteger('sequence');
            $t->date('due_date');
            $t->decimal('amount', 15, 2);
            $t->decimal('paid_amount', 15, 2)->default(0);
            $t->string('status', 20)->default('pending'); // pending|partial|paid|cancelled
            $t->dateTime('paid_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
            $t->index(['tenant_id', 'status', 'due_date'], 'agri_refund_inst_due_idx');
        });

        Schema::table('agri_contract_refunds', function (Blueprint $t) {
            $t->foreignId('agri_refund_installment_id')->nullable()->constrained('agri_refund_installments', null, 'agri_refunds_inst_fk')->nullOnDelete();
            $t->string('payment_method', 30)->default('cash');
            $t->string('receipt_number', 100)->nullable();
            $t->string('reference', 100)->nullable();
            $t->string('bank_name', 150)->nullable();
            $t->string('cheque_number', 100)->nullable();
            $t->date('cheque_date')->nullable();
        });

        Schema::table('agri_installments', fn (Blueprint $t) => $t->index(['tenant_id', 'status', 'due_date'], 'agri_inst_due_idx'));
        Schema::table('agri_installment_payments', fn (Blueprint $t) => $t->index(['tenant_id', 'paid_at'], 'agri_pay_date_idx'));
    }

    public function down(): void
    {
        // A tenant_id index must remain for the foreign keys; the original single-column ones are still there.
        Schema::table('agri_installment_payments', fn (Blueprint $t) => $t->dropIndex('agri_pay_date_idx'));
        Schema::table('agri_installments', fn (Blueprint $t) => $t->dropIndex('agri_inst_due_idx'));
        Schema::table('agri_contract_refunds', function (Blueprint $t) {
            $t->dropForeign('agri_refunds_inst_fk');
            $t->dropColumn(['agri_refund_installment_id', 'payment_method', 'receipt_number', 'reference', 'bank_name', 'cheque_number', 'cheque_date']);
        });
        Schema::dropIfExists('agri_refund_installments');
        Schema::table('agri_contracts', fn (Blueprint $t) => $t->dropColumn(['refund_closes_contract', 'refund_reason']));
        // The per-tenant unique key stays: numbers may now legitimately repeat across tenants.
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['name'] === $name);
    }
};
