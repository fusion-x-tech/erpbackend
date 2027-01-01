<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** فهارس على التواريخ اللي تقرير الأقساط بيفلتر بيها */
return new class extends Migration
{
    private const INDEXES = [
        'agri_installments' => 'due_date',
        'agri_refund_installments' => 'due_date',
        'agri_installment_payments' => 'paid_at',
        'agri_contract_refunds' => 'refunded_at',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->index($column, "{$table}_{$column}_report"));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex("{$table}_{$column}_report"));
        }
    }
};