<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agri_contracts', function (Blueprint $t) {
            $t->unsignedTinyInteger('duration_years')->default(1);
            $t->date('first_due_date')->nullable();
            $t->json('down_payment_info')->nullable();
            $t->string('services_payment_frequency', 20)->nullable();
            $t->unsignedTinyInteger('services_duration_years')->default(1);
            $t->date('services_first_due_date')->nullable();
            $t->decimal('services_down_amount', 15, 2)->default(0);
            $t->json('services_payment_info')->nullable();
        });

        // الأقساط القديمة تتحسب ضمن خطة المحاصيل
        Schema::table('agri_installments', function (Blueprint $t) {
            $t->string('type', 20)->default('crops')->index();
        });

        Schema::table('agri_installment_payments', function (Blueprint $t) {
            $t->string('payment_method', 30)->default('cash');
            $t->string('receipt_number', 100)->nullable()->index();
            $t->string('reference', 100)->nullable();
            $t->string('bank_name', 150)->nullable();
            $t->string('cheque_number', 100)->nullable();
            $t->date('cheque_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agri_contracts', fn (Blueprint $t) => $t->dropColumn([
            'duration_years', 'first_due_date', 'down_payment_info', 'services_payment_frequency',
            'services_duration_years', 'services_first_due_date', 'services_down_amount', 'services_payment_info',
        ]));
        Schema::table('agri_installments', fn (Blueprint $t) => $t->dropColumn('type'));
        Schema::table('agri_installment_payments', fn (Blueprint $t) => $t->dropColumn([
            'payment_method', 'receipt_number', 'reference', 'bank_name', 'cheque_number', 'cheque_date',
        ]));
    }
};