<?php

namespace App\Services;

use App\Models\AgriContract;
use App\Models\AgriContractCrop;
use App\Models\AgriContractPlot;
use App\Models\AgriContractRefund;
use App\Models\AgriContractService;
use App\Models\AgriInstallment;
use App\Models\AgriInstallmentPayment;
use App\Models\AgriLocation;
use App\Models\Treasury;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AgriInvestmentService
{
    /** frequency => [periods per year, months added per installment] */
    public const FREQUENCIES = [
        'monthly'    => ['periods' => 12, 'months' => 1],
        'quarterly'  => ['periods' => 4,  'months' => 3],
        'half_yearly' => ['periods' => 2, 'months' => 6],
        'yearly'     => ['periods' => 1,  'months' => 12],
    ];

    private const EPS = 0.0005;

    public function __construct(
        private readonly AgriAccountingPostingService $accounting,
        private readonly AccountLedgerService $ledger,
    ) {
    }

    public function create(array $data): AgriContract
    {
        return DB::transaction(function () use ($data) {
            $budget = round((float) $data['budget'], 2);
            $paid = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paid < 0) {
                throw new RuntimeException('المبلغ المدفوع لا يمكن أن يكون أقل من صفر');
            }
            if (empty($data['treasury_id'])) {
                throw new RuntimeException('يجب اختيار خزنة العقد لتسجيل التحصيلات محاسبياً');
            }

            $plotsInput = $data['plots'] ?? [];
            if (empty($plotsInput)) {
                throw new RuntimeException('يجب إضافة قطعة أرض واحدة على الأقل');
            }

            $cropsTotal = 0.0;
            $preparedPlots = [];

            foreach ($plotsInput as $plot) {
                $locationId = (int) $plot['agri_location_id'];
                $plotNumber = trim((string) $plot['plot_number']);
                $plotFeddan = (float) $plot['feddan'];

                $location = AgriLocation::lockForUpdate()->findOrFail($locationId);

                if ($plotFeddan <= 0) {
                    throw new RuntimeException('عدد فدادين القطعة يجب أن يكون أكبر من صفر');
                }

                // Same plot number cannot be booked twice in the same location (active contracts).
                $taken = AgriContractPlot::where('agri_location_id', $locationId)
                    ->where('plot_number', $plotNumber)
                    ->whereHas('contract', fn ($q) => $q->where('status', 'active'))
                    ->lockForUpdate()
                    ->exists();
                if ($taken) {
                    throw new RuntimeException("قطعة رقم {$plotNumber} محجوزة بالفعل في هذا المكان");
                }

                // Total booked feddans in the location cannot exceed its total.
                $used = (float) AgriContractPlot::where('agri_location_id', $locationId)
                    ->whereHas('contract', fn ($q) => $q->where('status', 'active'))
                    ->sum('feddan');
                if ($used + $plotFeddan > (float) $location->total_feddan + self::EPS) {
                    $available = round((float) $location->total_feddan - $used, 3);
                    throw new RuntimeException("الفدادين المطلوبة أكبر من المتاح في المكان (المتاح: {$available})");
                }

                $cropsInput = $plot['crops'] ?? [];
                if (empty($cropsInput)) {
                    throw new RuntimeException("يجب إضافة محصول واحد على الأقل للقطعة رقم {$plotNumber}");
                }

                $cropsFeddan = 0.0;
                foreach ($cropsInput as $crop) {
                    $cropsFeddan += (float) $crop['feddan'];
                    $cropsTotal += round((float) ($crop['total_price'] ?? 0), 2);
                }
                if (abs($cropsFeddan - $plotFeddan) > self::EPS) {
                    throw new RuntimeException("مجموع فدادين محاصيل القطعة رقم {$plotNumber} يجب أن يساوي فدادين القطعة ({$plotFeddan})");
                }

                $preparedPlots[] = ['location' => $location, 'plot_number' => $plotNumber, 'feddan' => $plotFeddan, 'crops' => $cropsInput];
            }

            // Duplicate plot numbers inside the same request / same location.
            $seen = [];
            foreach ($preparedPlots as $p) {
                $key = $p['location']->id . '|' . $p['plot_number'];
                if (isset($seen[$key])) {
                    throw new RuntimeException("قطعة رقم {$p['plot_number']} مكررة في العقد");
                }
                $seen[$key] = true;
            }

            $cropsTotal = round($cropsTotal, 2);
            if ($cropsTotal > $budget + 0.005) {
                throw new RuntimeException('مجموع أسعار المحاصيل أكبر من ميزانية العميل');
            }

            $servicesTotal = 0.0;
            foreach (($data['services'] ?? []) as $s) {
                $servicesTotal += round((float) ($s['price'] ?? 0), 2);
            }
            $servicesTotal = round($servicesTotal, 2);

            $frequency = $data['payment_frequency'] ?? 'monthly';
            if (!isset(self::FREQUENCIES[$frequency])) {
                throw new RuntimeException('نوع الدفع غير صحيح');
            }

            $grandTotal = round($cropsTotal + $servicesTotal, 2);
            $remaining = round($grandTotal - $paid, 2);
            if ($remaining < -0.005) {
                throw new RuntimeException('المبلغ المدفوع أكبر من إجمالي العقد');
            }
            $treasury = Treasury::lockForUpdate()->findOrFail((int) $data['treasury_id']);

            $contract = AgriContract::create([
                'contract_number' => $this->nextNumber(),
                'customer_id' => $data['customer_id'],
                'sales_representative_id' => $data['sales_representative_id'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
                'treasury_id' => $data['treasury_id'] ?? null,
                'currency_id' => $data['currency_id'] ?? null,
                'budget' => $budget,
                'paid_amount' => $paid,
                'crops_total' => $cropsTotal,
                'services_total' => $servicesTotal,
                'grand_total' => $grandTotal,
                'payment_frequency' => $frequency,
                'start_date' => $data['start_date'] ?? now()->toDateString(),
                'status' => 'active',
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            foreach ($preparedPlots as $p) {
                $plotRow = AgriContractPlot::create([
                    'agri_contract_id' => $contract->id,
                    'agri_location_id' => $p['location']->id,
                    'plot_number' => $p['plot_number'],
                    'feddan' => $p['feddan'],
                ]);
                foreach ($p['crops'] as $crop) {
                    AgriContractCrop::create([
                        'agri_contract_id' => $contract->id,
                        'agri_contract_plot_id' => $plotRow->id,
                        'product_id' => $crop['product_id'],
                        'feddan' => $crop['feddan'],
                        'total_price' => round((float) ($crop['total_price'] ?? 0), 2),
                        'notes' => $crop['notes'] ?? null,
                    ]);
                }
            }

            foreach (($data['services'] ?? []) as $s) {
                AgriContractService::create([
                    'agri_contract_id' => $contract->id,
                    'agri_service_id' => $s['agri_service_id'],
                    'price' => round((float) ($s['price'] ?? 0), 2),
                    'notes' => $s['notes'] ?? null,
                ]);
            }

            $this->generateInstallments($contract, $remaining);

            $this->accounting->postContract($contract);
            if ($paid > 0) {
                $this->ledger->initializeTreasuryAccount($treasury);
                $treasury->increment('balance', $paid);
                $contract->setRelation('treasury', $treasury);
                $this->accounting->postInitialCollection($contract, $paid);
            }

            return $contract->fresh([
                'customer', 'salesRepresentative', 'branch', 'treasury', 'currency',
                'plots.location', 'plots.crops.product', 'services.service', 'installments', 'refunds.treasury',
            ]);
        });
    }

    public function cancel(int $id): AgriContract
    {
        return DB::transaction(function () use ($id) {
            $contract = AgriContract::lockForUpdate()->findOrFail($id);
            if ($contract->status === 'cancelled') {
                throw new RuntimeException('العقد ملغي بالفعل');
            }
            $refunded = (float) $contract->refunds()->sum('amount');
            if ((float) $contract->paid_amount - $refunded > 0.005) {
                throw new RuntimeException('لا يمكن إلغاء العقد قبل رد جميع المبالغ المحصلة للعميل');
            }
            $this->accounting->reverseContract($contract);
            $contract->update(['status' => 'cancelled']);
            $contract->installments()->where('status', '!=', 'cancelled')->update(['status' => 'cancelled']);
            return $contract->fresh(['plots.location', 'plots.crops.product', 'services.service', 'installments.payments', 'refunds.treasury', 'customer', 'treasury']);
        });
    }

    public function refund(int $contractId, float $amount, ?string $notes = null, ?int $createdBy = null): AgriContract
    {
        return DB::transaction(function () use ($contractId, $amount, $notes, $createdBy) {
            $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
            if ($contract->status !== 'active') {
                throw new RuntimeException('لا يمكن رد مبلغ لعقد غير نشط');
            }
            if (!$contract->treasury_id) {
                throw new RuntimeException('لا توجد خزنة مرتبطة بالعقد لصرف المبلغ المسترد');
            }

            $amount = round($amount, 2);
            $alreadyRefunded = (float) $contract->refunds()->sum('amount');
            $refundable = round((float) $contract->paid_amount - $alreadyRefunded, 2);
            if ($amount <= 0 || $amount > $refundable) {
                throw new RuntimeException("قيمة الرد يجب أن تكون أكبر من صفر ولا تتجاوز المبلغ المحصل غير المسترد ({$refundable})");
            }

            $treasury = Treasury::lockForUpdate()->findOrFail($contract->treasury_id);
            $this->ledger->initializeTreasuryAccount($treasury);
            if ((float) $treasury->balance + 0.005 < $amount) {
                throw new RuntimeException('رصيد الخزنة لا يكفي لصرف المبلغ المسترد');
            }

            $refund = AgriContractRefund::create([
                'agri_contract_id' => $contract->id,
                'treasury_id' => $treasury->id,
                'amount' => $amount,
                'refunded_at' => now(),
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);
            $treasury->decrement('balance', $amount);
            $refund->setRelation('contract', $contract->loadMissing('customer'));
            $refund->setRelation('treasury', $treasury);
            $this->accounting->postRefund($refund);

            $remainingRefund = $amount;
            $installments = AgriInstallment::where('agri_contract_id', $contract->id)
                ->where('paid_amount', '>', 0)
                ->orderByDesc('sequence')
                ->lockForUpdate()
                ->get();

            foreach ($installments as $installment) {
                if ($remainingRefund <= 0.005) {
                    break;
                }
                $reversedPayment = min($remainingRefund, (float) $installment->paid_amount);
                $installment->paid_amount = round((float) $installment->paid_amount - $reversedPayment, 2);
                $remainingRefund = round($remainingRefund - $reversedPayment, 2);
                $installment->status = $installment->paid_amount >= (float) $installment->amount - 0.005
                    ? 'paid'
                    : ($installment->paid_amount > 0 ? 'partial' : 'pending');
                if ($installment->paid_amount <= 0) {
                    $installment->paid_at = null;
                }
                $installment->save();
            }

            if ($remainingRefund > 0.005) {
                $lastDueDate = AgriInstallment::where('agri_contract_id', $contract->id)->max('due_date')
                    ?: $contract->start_date?->toDateString()
                    ?: now()->toDateString();
                $months = (int) (self::FREQUENCIES[$contract->payment_frequency]['months'] ?? 1);
                $sequence = (int) AgriInstallment::where('agri_contract_id', $contract->id)->max('sequence') + 1;
                AgriInstallment::create([
                    'agri_contract_id' => $contract->id,
                    'sequence' => $sequence,
                    'due_date' => Carbon::parse($lastDueDate)->addMonths($months)->toDateString(),
                    'amount' => $remainingRefund,
                    'paid_amount' => 0,
                    'status' => 'pending',
                    'is_extension' => true,
                    'note' => 'قسط مستحق مقابل مبلغ مسترد للعميل',
                ]);
            }

            return $contract->fresh(['customer', 'salesRepresentative', 'branch', 'treasury', 'currency', 'plots.location', 'plots.crops.product', 'services.service', 'installments.payments', 'refunds.treasury']);
        });
    }

    /**
     * Record a collection against an installment.
     *
     * - Partial payment: the shortfall is carried forward to the next
     *   installments (split equally), so the contract total never changes.
     * - If there is no next installment (last one still has a balance),
     *   a new extension installment is created for the shortfall with a
     *   promised payment date (reminder date) supplied by the collector.
     */
    public function payInstallment(int $contractId, int $installmentId, float $amount, ?string $promisedAt = null, ?string $notes = null, ?int $createdBy = null): AgriContract
    {
        return DB::transaction(function () use ($contractId, $installmentId, $amount, $promisedAt, $notes, $createdBy) {
            $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
            if ($contract->status !== 'active') {
                throw new RuntimeException('العقد غير نشط');
            }
            $installment = AgriInstallment::where('agri_contract_id', $contract->id)
                ->whereKey($installmentId)->lockForUpdate()->firstOrFail();

            if ($installment->status === 'cancelled') {
                throw new RuntimeException('هذا القسط ملغي');
            }

            $amount = round($amount, 2);
            if ($amount <= 0) {
                throw new RuntimeException('قيمة الدفعة يجب أن تكون أكبر من صفر');
            }
            $remainingOnInstallment = $installment->remaining();
            if ($amount > $remainingOnInstallment + 0.005) {
                throw new RuntimeException('المبلغ أكبر من المتبقي على هذا القسط');
            }
            if (!$contract->treasury_id) {
                throw new RuntimeException('لا توجد خزنة مرتبطة بالعقد لتسجيل التحصيل');
            }
            $treasury = Treasury::lockForUpdate()->findOrFail($contract->treasury_id);
            $this->ledger->initializeTreasuryAccount($treasury);

            // 1) Log the collection (تاريخ التحصيلة).
            $payment = AgriInstallmentPayment::create([
                'agri_contract_id' => $contract->id,
                'agri_installment_id' => $installment->id,
                'amount' => $amount,
                'paid_at' => now(),
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $installment->paid_amount = round((float) $installment->paid_amount + $amount, 2);
            $fullyPaid = $installment->paid_amount >= (float) $installment->amount - 0.005;
            $installment->status = $fullyPaid ? 'paid' : 'partial';
            $installment->paid_at = $installment->status === 'paid' ? now() : $installment->paid_at;
            if ($promisedAt) {
                $installment->promised_at = Carbon::parse($promisedAt);
            }
            $installment->save();

            $contract->paid_amount = round((float) $contract->paid_amount + $amount, 2);
            $contract->save();
            $treasury->increment('balance', $amount);
            $payment->setRelation('contract', $contract->loadMissing('customer', 'treasury'));
            $this->accounting->postInstallmentCollection($payment);

            // 2) Partial payment handling (الترحيل للشهر اللي بعده):
            // The shortfall stays recorded ONCE on this installment
            // (its `remaining`), so the schedule totals always match the
            // contract remaining balance — it is NOT duplicated onto the
            // next installments. If this is the LAST installment and a
            // balance is still owed, an extension installment is created
            // with the collector-supplied promised date (موعد الوعد /
            // التذكير), e.g. "next month" or "in two days".
            $shortfall = $installment->remaining();
            if ($shortfall > 0.005) {
                $this->handleShortfall($contract, $installment, $shortfall, $promisedAt);
            }

            return $contract->fresh(['installments.payments', 'plots.location', 'plots.crops.product', 'services.service', 'customer', 'treasury', 'refunds.treasury']);
        });
    }

    private function handleShortfall(AgriContract $contract, AgriInstallment $installment, float $shortfall, ?string $promisedAt): void
    {
        // Is there a later (non-extension) installment? Then the shortfall
        // simply stays on the current one as `remaining` (partial) — the
        // collector can collect the rest against the same installment, or
        // it will be seen as overdue. The promised date (if given) is
        // already saved on the installment for reminders.
        $hasNext = AgriInstallment::where('agri_contract_id', $contract->id)
            ->where('sequence', '>', $installment->sequence)
            ->where('status', '!=', 'cancelled')
            ->where('is_extension', false)
            ->lockForUpdate()
            ->exists();
        if ($hasNext) {
            return;
        }

        // Last installment (or a partially-paid extension) still has a
        // balance: move/extend it with a promised payment date.
        if ($installment->is_extension) {
            if ($promisedAt) {
                $installment->promised_at = Carbon::parse($promisedAt);
                $installment->due_date = Carbon::parse($promisedAt)->toDateString();
                $installment->save();
            }
            return;
        }

        $cfg = self::FREQUENCIES[$contract->payment_frequency] ?? ['months' => 1];
        $due = $promisedAt
            ? Carbon::parse($promisedAt)->toDateString()
            : Carbon::parse($installment->due_date ?? $contract->start_date ?? now())
                ->addMonths((int) $cfg['months'])->toDateString();

        $maxSeq = (int) AgriInstallment::where('agri_contract_id', $contract->id)->max('sequence');
        AgriInstallment::create([
            'agri_contract_id' => $contract->id,
            'sequence' => $maxSeq + 1,
            'due_date' => $due,
            'amount' => $shortfall,
            'paid_amount' => 0,
            'status' => 'pending',
            'is_extension' => true,
            'promised_at' => $promisedAt ? Carbon::parse($promisedAt) : null,
            'note' => 'تمديد: باقي القسط رقم ' . $installment->sequence . ' بعد تحصيل جزئي — موعد الوعد/التذكير: ' . $due,
        ]);

        // Move (not duplicate) the shortfall: shrink the original last
        // installment down to what was actually paid, so the schedule
        // total always equals the contract remaining balance.
        $installment->amount = round((float) $installment->paid_amount, 2);
        $installment->status = 'paid';
        $installment->paid_at = $installment->paid_at ?: now();
        $installment->save();
    }

    private function generateInstallments(AgriContract $contract, float $remaining): void
    {
        if ($remaining <= 0.005) {
            return;
        }
        $cfg = self::FREQUENCIES[$contract->payment_frequency];
        $periods = (int) $cfg['periods'];
        $months = (int) $cfg['months'];
        $start = $contract->start_date ? Carbon::parse($contract->start_date) : now();

        $base = round($remaining / $periods, 2);
        $allocated = 0.0;
        for ($i = 1; $i <= $periods; $i++) {
            $amount = $i === $periods ? round($remaining - $allocated, 2) : $base;
            $allocated = round($allocated + $amount, 2);
            AgriInstallment::create([
                'agri_contract_id' => $contract->id,
                'sequence' => $i,
                'due_date' => $start->copy()->addMonths($months * $i)->toDateString(),
                'amount' => $amount,
                'paid_amount' => 0,
                'status' => 'pending',
            ]);
        }
    }

    private function nextNumber(): string
    {
        $count = AgriContract::withTrashed()->count() + 1;
        return 'AGRI-' . now()->format('Y') . '-' . str_pad((string) $count, 5, '0', STR_PAD_LEFT);
    }
}
