<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AgriContract;
use App\Models\AgriContractRefund;
use App\Models\AgriInstallmentPayment;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Treasury;
use App\Models\WorkflowTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AgriAccountingPostingService
{
    public function __construct(
        private readonly AccountLedgerService $ledger,
        private readonly SubledgerPostingService $subledger,
    ) {
    }

    public function postContract(AgriContract $contract): ?JournalEntry
    {
        $contract->loadMissing('customer');
        $receivable = $this->subledger->customerAccount($contract->customer);
        $lines = [[$receivable, (float) $contract->grand_total, 0, 'ذمم العميل عن العقد']];

        if ((float) $contract->crops_total > 0) {
            $cropRevenue = $this->subledger->detailAccount(
                'revenue',
                '4118',
                'إيرادات عقود المحاصيل',
                'Agricultural crop contract revenue',
                '411',
                'المبيعات',
                'Sales',
            );
            if (!$cropRevenue->account_type) {
                $cropRevenue->forceFill(['account_type' => 'revenue', 'normal_balance' => 'credit'])->save();
            }
            if ($cropRevenue->is_header || $cropRevenue->account_type !== 'revenue') {
                throw new RuntimeException('حساب إيراد المحاصيل 4118 غير صالح');
            }
            $lines[] = [$cropRevenue, 0, (float) $contract->crops_total, 'إيراد المحاصيل'];
        }

        if ((float) $contract->services_total > 0) {
            $serviceRevenue = Account::query()->withoutGlobalScopes()->where('code', '4113')->first();
            if ($serviceRevenue && !$serviceRevenue->account_type) {
                $serviceRevenue->forceFill(['account_type' => 'revenue', 'normal_balance' => 'credit'])->save();
            }
            if (!$serviceRevenue || $serviceRevenue->is_header || $serviceRevenue->account_type !== 'revenue') {
                throw new RuntimeException('حساب إيراد الخدمات 4113 غير موجود أو غير صالح');
            }
            $lines[] = [$serviceRevenue, 0, (float) $contract->services_total, 'إيراد الخدمات الثانوية'];
        }

        return $this->post(
            'agri-contract:' . $contract->id . ':accrual',
            $contract,
            'agri_contract_accrued',
            $lines,
            'AGRI-C-' . $contract->id,
            $contract->start_date?->toDateString(),
            $contract->treasury_id,
            $contract->branch_id,
            'إثبات إيراد عقد الاستثمار الزراعي ' . $contract->contract_number,
            'Agricultural investment contract revenue ' . $contract->contract_number,
        );
    }

    public function postInitialCollection(AgriContract $contract, float $amount): ?JournalEntry
    {
        return $this->postCollection(
            'agri-contract:' . $contract->id . ':initial-collection',
            $contract,
            $contract->customer,
            $contract->treasury,
            $amount,
            'تحصيل الدفعة الأولى للعقد ' . $contract->contract_number,
            'Initial collection for contract ' . $contract->contract_number,
            'agri_contract_initial_collection_posted',
        );
    }

    public function postInstallmentCollection(AgriInstallmentPayment $payment): ?JournalEntry
    {
        $payment->loadMissing('contract.customer', 'contract.treasury');
        $contract = $payment->contract;

        return $this->postCollection(
            'agri-installment-payment:' . $payment->id,
            $payment,
            $contract->customer,
            $contract->treasury,
            (float) $payment->amount,
            'تحصيل قسط للعقد ' . $contract->contract_number,
            'Installment collection for contract ' . $contract->contract_number,
            'agri_installment_collection_posted',
        );
    }

    public function postRefund(AgriContractRefund $refund): ?JournalEntry
    {
        $refund->loadMissing('contract.customer', 'treasury');

        return $this->postCollection(
            'agri-contract-refund:' . $refund->id,
            $refund,
            $refund->contract->customer,
            $refund->treasury,
            (float) $refund->amount,
            'رد مبلغ للعقد ' . $refund->contract->contract_number,
            'Refund for contract ' . $refund->contract->contract_number,
            'agri_contract_refund_posted',
            true,
        );
    }

    public function reverseContract(AgriContract $contract): ?JournalEntry
    {
        return DB::transaction(function () use ($contract) {
            $eventKey = 'agri-contract:' . $contract->id . ':cancellation';
            $existing = WorkflowTransaction::where('event_key', $eventKey)
                ->whereNotNull('journal_entry_id')
                ->first();
            if ($existing) {
                return $existing->journalEntry;
            }

            $accrualWorkflow = WorkflowTransaction::where('event_key', 'agri-contract:' . $contract->id . ':accrual')
                ->whereNotNull('journal_entry_id')
                ->first();
            $accrual = $accrualWorkflow?->journalEntry;

            if (!$accrual || $accrual->status !== 'posted') {
                WorkflowTransaction::capture($eventKey, $contract, 'agri_contract_cancelled', [
                    'original_journal_entry_id' => $accrual?->id,
                ], null, null, 'completed');
                return null;
            }

            $accrual->load('lines');
            $reversal = JournalEntry::create([
                'entry_date' => now()->toDateString(),
                'entry_number' => 'AGRI-X-' . $contract->id,
                'description_ar' => 'عكس إيراد عقد الاستثمار الزراعي ' . $contract->contract_number,
                'description_en' => 'Reverse agricultural investment contract ' . $contract->contract_number,
                'status' => 'posted',
                'treasury_id' => $contract->treasury_id,
                'branch_id' => $contract->branch_id,
                'reversal_of_id' => $accrual->id,
                'reversal_reason' => 'إلغاء عقد الاستثمار الزراعي',
                'source_type' => AgriContract::class,
                'source_id' => $contract->id,
                'posted_by' => auth()->id(),
                'posted_at' => now(),
            ]);

            foreach ($accrual->lines as $line) {
                $debit = (float) $line->credit;
                $credit = (float) $line->debit;
                $reversal->lines()->create([
                    'account_id' => $line->account_id,
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => 'عكس قيد العقد',
                ]);
                $this->ledger->updateTotals(Account::query()->withoutGlobalScopes()->findOrFail($line->account_id), $debit, $credit);
            }

            $accrual->update(['status' => 'cancelled']);
            $accrualWorkflow?->update(['status' => 'reversed']);
            WorkflowTransaction::capture($eventKey, $contract, 'agri_contract_cancelled', [
                'original_journal_entry_id' => $accrual->id,
            ], $reversal->id, null, 'completed');

            return $reversal;
        });
    }

    private function postCollection(
        string $eventKey,
        Model $source,
        Customer $customer,
        ?Treasury $treasury,
        float $amount,
        string $descriptionAr,
        string $descriptionEn,
        string $event,
        bool $refund = false,
    ): ?JournalEntry {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }
        if (!$treasury) {
            throw new RuntimeException('الخزنة المحددة للعقد غير موجودة');
        }

        $existing = WorkflowTransaction::where('event_key', $eventKey)
            ->whereNotNull('journal_entry_id')
            ->first();
        if ($existing) {
            return $existing->journalEntry;
        }

        $cash = $this->ledger->treasuryAccount($treasury);
        $receivable = $this->subledger->customerAccount($customer);

        return DB::transaction(function () use ($eventKey, $source, $amount, $descriptionAr, $descriptionEn, $event, $refund, $treasury, $cash, $receivable) {
            $existing = WorkflowTransaction::where('event_key', $eventKey)
                ->whereNotNull('journal_entry_id')
                ->first();
            if ($existing) {
                return $existing->journalEntry;
            }

            $journal = JournalEntry::create([
                'entry_date' => now()->toDateString(),
                'entry_number' => strtoupper(str_replace([':', '-'], '-', $eventKey)),
                'description_ar' => $descriptionAr,
                'description_en' => $descriptionEn,
                'status' => 'posted',
                'treasury_id' => $treasury->id,
                'branch_id' => $treasury->branch_id,
                'source_type' => $source::class,
                'source_id' => $source->getKey(),
                'posted_by' => auth()->id(),
                'posted_at' => now(),
            ]);

            $journal->lines()->createMany($refund
                ? [
                    ['account_id' => $receivable->id, 'debit' => $amount, 'credit' => 0, 'description' => 'إعادة المبلغ إلى ذمم العميل'],
                    ['account_id' => $cash->id, 'debit' => 0, 'credit' => $amount, 'description' => 'صرف رد المبلغ من الخزنة'],
                ]
                : [
                    ['account_id' => $cash->id, 'debit' => $amount, 'credit' => 0, 'description' => 'تحصيل نقدي في الخزنة'],
                    ['account_id' => $receivable->id, 'debit' => 0, 'credit' => $amount, 'description' => 'تسوية ذمم العميل'],
                ]);

            $this->ledger->updateTotals($refund ? $receivable : $cash, $amount, 0);
            $this->ledger->updateTotals($refund ? $cash : $receivable, 0, $amount);

            WorkflowTransaction::capture($eventKey, $source, $event, ['amount' => $amount], $journal->id, null, 'completed');
            return $journal;
        });
    }

    private function post(
        string $eventKey,
        AgriContract $contract,
        string $event,
        array $lines,
        string $entryNumber,
        ?string $date,
        ?int $treasuryId,
        ?int $branchId,
        string $descriptionAr,
        string $descriptionEn,
    ): ?JournalEntry {
        $existing = WorkflowTransaction::where('event_key', $eventKey)
            ->whereNotNull('journal_entry_id')
            ->first();
        if ($existing) {
            return $existing->journalEntry;
        }

        $lines = array_values(array_filter($lines, fn ($line) => (float) $line[1] > 0 || (float) $line[2] > 0));
        if (!$lines) {
            WorkflowTransaction::capture($eventKey, $contract, $event, ['amount' => 0], null, null, 'completed');
            return null;
        }
        $debitTotal = array_sum(array_map(fn ($line) => (float) $line[1], $lines));
        $creditTotal = array_sum(array_map(fn ($line) => (float) $line[2], $lines));
        if (abs($debitTotal - $creditTotal) > 0.005) {
            throw new RuntimeException('تعذر ترحيل قيد عقد غير متوازن');
        }

        return DB::transaction(function () use ($eventKey, $contract, $event, $lines, $entryNumber, $date, $treasuryId, $branchId, $descriptionAr, $descriptionEn) {
            $existing = WorkflowTransaction::where('event_key', $eventKey)
                ->whereNotNull('journal_entry_id')
                ->first();
            if ($existing) {
                return $existing->journalEntry;
            }

            $journal = JournalEntry::create([
                'entry_date' => $date ?? now()->toDateString(),
                'entry_number' => $entryNumber,
                'description_ar' => $descriptionAr,
                'description_en' => $descriptionEn,
                'status' => 'posted',
                'treasury_id' => $treasuryId,
                'branch_id' => $branchId,
                'source_type' => AgriContract::class,
                'source_id' => $contract->id,
                'posted_by' => auth()->id(),
                'posted_at' => now(),
            ]);

            foreach ($lines as [$account, $debit, $credit, $description]) {
                $debit = round((float) $debit, 2);
                $credit = round((float) $credit, 2);
                $journal->lines()->create([
                    'account_id' => $account->id,
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => $description,
                ]);
                $this->ledger->updateTotals($account, $debit, $credit);
            }

            WorkflowTransaction::capture($eventKey, $contract, $event, [
                'amount' => round((float) $contract->grand_total, 2),
            ], $journal->id, null, 'completed');

            return $journal;
        });
    }
}
