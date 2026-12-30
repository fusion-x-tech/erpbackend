<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * تحصيلات واسترجاعات الاستثمار الزراعي القديمة كانت بتحرّك رصيد الخزنة وتعمل قيد من غير ما تتسجل في حركات الخزنة.
 * هنا بنضيف الحركة الناقصة من القيد نفسه: نفس التاريخ والمبلغ والخزنة، والأرصدة مابتتغيرش.
 */
return new class extends Migration
{
    private const EVENTS = [
        'agri_contract_initial_collection_posted' => ['in', 'agri_contracts', 'x.id'],
        'agri_installment_collection_posted' => ['in', 'agri_installment_payments', 'x.agri_contract_id'],
        'agri_contract_refund_posted' => ['out', 'agri_contract_refunds', 'x.agri_contract_id'],
    ];

    public function up(): void
    {
        foreach (self::EVENTS as $event => [$type, $table, $contractId]) {
            DB::insert("
                INSERT INTO treasury_transactions
                    (tenant_id, branch_id, treasury_id, reference_type, reference_id, type, amount, description, created_at, updated_at)
                SELECT j.tenant_id, j.branch_id, j.treasury_id, j.source_type, j.source_id, '{$type}',
                    (SELECT SUM(l.debit) FROM journal_entry_lines l WHERE l.journal_entry_id = j.id),
                    CONCAT_WS(' - ', j.description_ar, cu.name), COALESCE(j.posted_at, j.created_at), NOW()
                FROM workflow_transactions w
                JOIN journal_entries j ON j.id = w.journal_entry_id
                JOIN {$table} x ON x.id = j.source_id AND x.deleted_at IS NULL
                JOIN agri_contracts c ON c.id = {$contractId}
                LEFT JOIN customers cu ON cu.id = c.customer_id
                WHERE w.event = ? AND j.treasury_id IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM treasury_transactions t WHERE t.reference_type = j.source_type AND t.reference_id = j.source_id)
            ", [$event]);
        }
    }

    /** الحركات دي حصلت فعلاً، فمابتتمسحش مع الرجوع */
    public function down(): void
    {
    }
};
