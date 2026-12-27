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
use App\Support\AgriPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AgriInvestmentService
{
    public const FREQUENCIES = [
        'monthly'     => ['periods' => 12, 'months' => 1],
        'quarterly'   => ['periods' => 4,  'months' => 3],
        'half_yearly' => ['periods' => 2,  'months' => 6],
        'yearly'      => ['periods' => 1,  'months' => 12],
    ];

    private const EPS = 0.0005;

    private const RELATIONS = [
        'customer', 'salesRepresentative', 'branch', 'treasury', 'currency', 'plots.location',
        'plots.crops.product', 'services.service', 'installments.payments', 'refunds.treasury',
    ];

    public function __construct(
        private readonly AgriAccountingPostingService $accounting,
        private readonly AccountLedgerService $ledger,
    ) {
    }

    public function create(array $data): AgriContract
    {
        return DB::transaction(function () use ($data) {
            if (empty($data['treasury_id'])) {
                throw new RuntimeException('يجب اختيار خزنة العقد');
            }

            [$plots, $cropsTotal] = $this->preparePlots($data['plots'] ?? []);

            $budget = round((float) $data['budget'], 2);
            if ($cropsTotal > $budget + 0.005) {
                throw new RuntimeException('مجموع أسعار المحاصيل أكبر من ميزانية العميل بمقدار ' . round($cropsTotal - $budget, 2));
            }

            $servicesTotal = round(collect($data['services'] ?? [])->sum(fn ($s) => round((float) $s['price'], 2)), 2);
            $start = Carbon::parse($data['start_date'] ?? now())->startOfDay();

            $cropsDown = round((float) ($data['paid_amount'] ?? 0), 2);
            $servicesDown = $servicesTotal > 0 ? round((float) ($data['services_paid_amount'] ?? 0), 2) : 0.0;
            if ($cropsDown < 0 || $cropsDown > $cropsTotal + 0.005) {
                throw new RuntimeException('مقدم المحاصيل لا يمكن أن يزيد عن إجمالي المحاصيل');
            }
            if ($servicesDown < 0 || $servicesDown > $servicesTotal + 0.005) {
                throw new RuntimeException('مقدم الخدمات لا يمكن أن يزيد عن إجمالي الخدمات');
            }

            $cropsPay = AgriPayment::details($data['down_payment'] ?? [], $cropsDown);
            $servicesPay = $servicesTotal > 0
                ? AgriPayment::details($data['services_down_payment'] ?? [], $servicesDown)
                : [];
            AgriPayment::assertReceiptIsNew($cropsPay['receipt_number'] ?? null);
            AgriPayment::assertReceiptIsNew($servicesPay['receipt_number'] ?? null);

            $cropsPlan = $this->buildPlan(
                round($cropsTotal - $cropsDown, 2), $start, $data['payment_frequency'],
                (int) ($data['duration_years'] ?? 1), $data['first_due_date'] ?? null, $data['schedule'] ?? null
            );
            $servicesPlan = $servicesTotal > 0 ? $this->buildPlan(
                round($servicesTotal - $servicesDown, 2), $start,
                $data['services_payment_frequency'] ?? 'monthly',
                (int) ($data['services_duration_years'] ?? 1),
                $data['services_first_due_date'] ?? null, $data['services_schedule'] ?? null
            ) : null;

            $treasury = Treasury::lockForUpdate()->findOrFail((int) $data['treasury_id']);
            $paid = round($cropsDown + $servicesDown, 2);

            $contract = AgriContract::create([
                'contract_number' => $this->nextNumber(),
                'customer_id' => $data['customer_id'],
                'sales_representative_id' => $data['sales_representative_id'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
                'treasury_id' => $treasury->id,
                'currency_id' => $data['currency_id'] ?? null,
                'budget' => $budget,
                'paid_amount' => $paid,
                'crops_total' => $cropsTotal,
                'services_total' => $servicesTotal,
                'grand_total' => round($cropsTotal + $servicesTotal, 2),
                'payment_frequency' => $cropsPlan['frequency'],
                'duration_years' => $cropsPlan['years'],
                'first_due_date' => $cropsPlan['first_due'],
                'down_payment_info' => $cropsPay ?: null,
                'services_payment_frequency' => $servicesPlan['frequency'] ?? null,
                'services_duration_years' => $servicesPlan['years'] ?? 1,
                'services_first_due_date' => $servicesPlan['first_due'] ?? null,
                'services_down_amount' => $servicesDown,
                'services_payment_info' => $servicesPay ?: null,
                'start_date' => $start->toDateString(),
                'status' => 'active',
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null,
            ]);

            foreach ($plots as $p) {
                $row = AgriContractPlot::create([
                    'agri_contract_id' => $contract->id,
                    'agri_location_id' => $p['location_id'],
                    'plot_number' => $p['plot_number'],
                    'feddan' => $p['feddan'],
                ]);
                foreach ($p['crops'] as $crop) {
                    AgriContractCrop::create([
                        'agri_contract_id' => $contract->id,
                        'agri_contract_plot_id' => $row->id,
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
                    'price' => round((float) $s['price'], 2),
                    'notes' => $s['notes'] ?? null,
                ]);
            }

            $sequence = 1;
            foreach (['crops' => $cropsPlan, 'services' => $servicesPlan] as $type => $plan) {
                foreach ($plan['rows'] ?? [] as $row) {
                    AgriInstallment::create($row + [
                        'agri_contract_id' => $contract->id,
                        'type' => $type,
                        'sequence' => $sequence++,
                        'paid_amount' => 0,
                        'status' => 'pending',
                    ]);
                }
            }

            $this->accounting->postContract($contract);
            if ($paid > 0) {
                $this->ledger->initializeTreasuryAccount($treasury);
                $treasury->increment('balance', $paid);
                $contract->setRelation('treasury', $treasury);
                $this->accounting->postInitialCollection($contract, $paid);
            }

            return $contract->fresh(self::RELATIONS);
        });
    }

    private function preparePlots(array $input): array
    {
        if (!$input) {
            throw new RuntimeException('يجب إضافة قطعة أرض واحدة على الأقل');
        }
        $plots = [];
        $seen = [];
        $requested = [];
        $total = 0.0;

        foreach ($input as $plot) {
            $locationId = (int) $plot['agri_location_id'];
            $number = trim((string) $plot['plot_number']);
            $feddan = (float) $plot['feddan'];
            $location = AgriLocation::lockForUpdate()->findOrFail($locationId);

            if (isset($seen["$locationId|$number"])) {
                throw new RuntimeException("قطعة رقم {$number} مكررة في العقد");
            }
            $seen["$locationId|$number"] = true;

            $active = AgriContractPlot::where('agri_location_id', $locationId)
                ->whereHas('contract', fn ($q) => $q->where('status', 'active'));
            if ((clone $active)->where('plot_number', $number)->exists()) {
                throw new RuntimeException("قطعة رقم {$number} محجوزة بالفعل");
            }

            // نجمع كل قطع نفس المكان داخل الطلب
            $requested[$locationId] = ($requested[$locationId] ?? 0) + $feddan;
            $used = (float) $active->sum('feddan');
            if ($used + $requested[$locationId] > (float) $location->total_feddan + self::EPS) {
                $available = round((float) $location->total_feddan - $used, 3);
                throw new RuntimeException("الفدادين المطلوبة أكبر من المتاح في {$location->name} (المتاح: {$available})");
            }

            $crops = $plot['crops'] ?? [];
            if (abs(collect($crops)->sum(fn ($c) => (float) $c['feddan']) - $feddan) > self::EPS) {
                throw new RuntimeException("مجموع فدادين محاصيل القطعة {$number} يجب أن يساوي {$feddan}");
            }
            foreach ($crops as $c) {
                $total += round((float) ($c['total_price'] ?? 0), 2);
            }
            $plots[] = ['location_id' => $locationId, 'plot_number' => $number, 'feddan' => $feddan, 'crops' => $crops];
        }

        return [$plots, round($total, 2)];
    }

    private function buildPlan(float $remaining, Carbon $start, string $frequency, int $years, ?string $firstDue, ?array $custom): array
    {
        $cfg = self::FREQUENCIES[$frequency] ?? throw new RuntimeException('نوع الدفع غير صحيح');
        if ($years < 1 || $years > 10) {
            throw new RuntimeException('عدد السنين من 1 إلى 10');
        }
        $first = $firstDue ? Carbon::parse($firstDue)->startOfDay() : $start->copy()->addMonthsNoOverflow($cfg['months']);
        if ($first->lt($start)) {
            throw new RuntimeException('تاريخ أول قسط لا يمكن أن يسبق بداية العقد');
        }
        $plan = ['frequency' => $frequency, 'years' => $years, 'first_due' => $first->toDateString(), 'rows' => []];
        if ($remaining <= 0.005) {
            return $plan;
        }

        $count = $cfg['periods'] * $years;

        if ($custom) {
            if (count($custom) !== $count) {
                throw new RuntimeException("عدد الأقساط يجب أن يكون {$count}");
            }
            $previous = $start->toDateString();
            foreach ($custom as $row) {
                $date = Carbon::parse($row['due_date'])->toDateString();
                $amount = round((float) $row['amount'], 2);
                if ($amount <= 0 || $date < $previous) {
                    throw new RuntimeException('راجع جدول الأقساط: القيم أكبر من صفر والتواريخ بالترتيب');
                }
                $previous = $date;
                $plan['rows'][] = ['due_date' => $date, 'amount' => $amount];
            }
            if (abs(array_sum(array_column($plan['rows'], 'amount')) - $remaining) > 0.005) {
                throw new RuntimeException("مجموع الأقساط يجب أن يساوي {$remaining}");
            }
            return $plan;
        }

        $cents = (int) round($remaining * 100);
        if ($cents < $count) {
            throw new RuntimeException('المبلغ المتبقي أصغر من أن يقسم على هذا العدد');
        }
        $base = intdiv($cents, $count);
        for ($i = 0; $i < $count; $i++) {
            $plan['rows'][] = [
                'due_date' => $first->copy()->addMonthsNoOverflow($i * $cfg['months'])->toDateString(),
                'amount' => ($i === $count - 1 ? $cents - $base * ($count - 1) : $base) / 100,
            ];
        }
        return $plan;
    }

    public function cancel(int $id): AgriContract
    {
        return DB::transaction(function () use ($id) {
            $contract = AgriContract::lockForUpdate()->findOrFail($id);
            if ($contract->status === 'cancelled') {
                throw new RuntimeException('العقد ملغي بالفعل');
            }
            if ((float) $contract->paid_amount - (float) $contract->refunds()->sum('amount') > 0.005) {
                throw new RuntimeException('لا يمكن إلغاء العقد قبل رد جميع المبالغ المحصلة للعميل');
            }
            $this->accounting->reverseContract($contract);
            $contract->update(['status' => 'cancelled']);
            $contract->installments()->where('status', '!=', 'cancelled')->update(['status' => 'cancelled']);
            return $contract->fresh(self::RELATIONS);
        });
    }

    public function refund(int $contractId, float $amount, ?string $notes = null, ?int $createdBy = null): AgriContract
    {
        return DB::transaction(function () use ($contractId, $amount, $notes, $createdBy) {
            $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
            if ($contract->status !== 'active' || !$contract->treasury_id) {
                throw new RuntimeException('لا يمكن رد مبلغ لهذا العقد');
            }
            $amount = round($amount, 2);
            $refundable = round((float) $contract->paid_amount - (float) $contract->refunds()->sum('amount'), 2);
            if ($amount <= 0 || $amount > $refundable) {
                throw new RuntimeException("قيمة الرد يجب ألا تتجاوز {$refundable}");
            }
            $treasury = Treasury::lockForUpdate()->findOrFail($contract->treasury_id);
            $this->ledger->initializeTreasuryAccount($treasury);
            if ((float) $treasury->balance + 0.005 < $amount) {
                throw new RuntimeException('رصيد الخزنة لا يكفي');
            }

            $refund = AgriContractRefund::create([
                'agri_contract_id' => $contract->id, 'treasury_id' => $treasury->id, 'amount' => $amount,
                'refunded_at' => now(), 'notes' => $notes, 'created_by' => $createdBy,
            ]);
            $treasury->decrement('balance', $amount);
            $refund->setRelation('contract', $contract->loadMissing('customer'));
            $refund->setRelation('treasury', $treasury);
            $this->accounting->postRefund($refund);

            $left = $amount;
            $paidRows = AgriInstallment::where('agri_contract_id', $contract->id)
                ->where('paid_amount', '>', 0)->orderByDesc('sequence')->lockForUpdate()->get();
            foreach ($paidRows as $row) {
                if ($left <= 0.005) {
                    break;
                }
                $reverse = min($left, (float) $row->paid_amount);
                $row->paid_amount = round((float) $row->paid_amount - $reverse, 2);
                $left = round($left - $reverse, 2);
                $row->status = $row->paid_amount > 0 ? 'partial' : 'pending';
                if ($row->paid_amount <= 0) {
                    $row->paid_at = null;
                }
                $row->save();
            }

            // الباقي من المقدم: يرجع كقسط مستحق على نفس الخطة
            $servicesPart = min($left, (float) $contract->services_down_amount);
            foreach (['services' => $servicesPart, 'crops' => round($left - $servicesPart, 2)] as $type => $value) {
                if ($value > 0.005) {
                    $this->addExtension($contract, $type, $value, now()->addMonth()->toDateString(), 'قسط مقابل مبلغ مسترد للعميل');
                }
            }

            return $contract->fresh(self::RELATIONS);
        });
    }

    /** تحصيل على قسط. طريقة "آجل" = تأجيل بموعد جديد بدون تحصيل. */
    public function payInstallment(int $contractId, int $installmentId, float $amount, array $payment, ?string $promisedAt = null, ?string $notes = null, ?int $createdBy = null): AgriContract
    {
        return DB::transaction(function () use ($contractId, $installmentId, $amount, $payment, $promisedAt, $notes, $createdBy) {
            $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
            if ($contract->status !== 'active') {
                throw new RuntimeException('العقد غير نشط');
            }
            $row = AgriInstallment::where('agri_contract_id', $contract->id)
                ->whereKey($installmentId)->lockForUpdate()->firstOrFail();
            if ($row->status === 'cancelled' || $row->remaining() <= 0.005) {
                throw new RuntimeException('لا يوجد مستحق على هذا القسط');
            }

            $amount = round($amount, 2);
            $details = AgriPayment::details($payment, $amount);

            if ($details && $details['method'] === 'deferred') {
                if (!$promisedAt) {
                    throw new RuntimeException('حدد موعد السداد الآجل');
                }
                $row->promised_at = Carbon::parse($promisedAt);
                $row->note = $notes ?: $row->note;
                $row->save();
                return $contract->fresh(self::RELATIONS);
            }

            if ($amount <= 0 || $amount > $row->remaining() + 0.005) {
                throw new RuntimeException('قيمة الدفعة يجب أن تكون بين صفر والمتبقي على القسط');
            }
            if (!$contract->treasury_id) {
                throw new RuntimeException('لا توجد خزنة مرتبطة بالعقد');
            }
            AgriPayment::assertReceiptIsNew($details['receipt_number']);

            $treasury = Treasury::lockForUpdate()->findOrFail($contract->treasury_id);
            $this->ledger->initializeTreasuryAccount($treasury);

            $method = $details['method'];
            unset($details['method']);
            $record = AgriInstallmentPayment::create($details + [
                'payment_method' => $method,
                'agri_contract_id' => $contract->id,
                'agri_installment_id' => $row->id,
                'amount' => $amount,
                'paid_at' => now(),
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $row->paid_amount = round((float) $row->paid_amount + $amount, 2);
            $full = $row->paid_amount >= (float) $row->amount - 0.005;
            $row->status = $full ? 'paid' : 'partial';
            if ($full) {
                $row->paid_at = now();
            }
            if ($promisedAt) {
                $row->promised_at = Carbon::parse($promisedAt);
            }
            $row->save();

            $contract->paid_amount = round((float) $contract->paid_amount + $amount, 2);
            $contract->save();
            $treasury->increment('balance', $amount);
            $record->setRelation('contract', $contract->loadMissing('customer', 'treasury'));
            $this->accounting->postInstallmentCollection($record);

            if ($row->remaining() > 0.005) {
                $this->handleShortfall($contract, $row, $row->remaining(), $promisedAt);
            }

            return $contract->fresh(self::RELATIONS);
        });
    }

    /** لو آخر قسط في خطته اتدفع جزئياً، الباقي يتنقل لقسط تمديد */
    private function handleShortfall(AgriContract $contract, AgriInstallment $row, float $shortfall, ?string $promisedAt): void
    {
        $hasNext = AgriInstallment::where('agri_contract_id', $contract->id)
            ->where('type', $row->type)->where('sequence', '>', $row->sequence)
            ->where('status', '!=', 'cancelled')->where('is_extension', false)->exists();
        if ($hasNext) {
            return;
        }
        if ($row->is_extension) {
            if ($promisedAt) {
                $row->due_date = Carbon::parse($promisedAt)->toDateString();
                $row->save();
            }
            return;
        }

        $frequency = $row->type === 'services' ? $contract->services_payment_frequency : $contract->payment_frequency;
        $due = $promisedAt
            ? Carbon::parse($promisedAt)->toDateString()
            : Carbon::parse($row->due_date)->addMonthsNoOverflow(self::FREQUENCIES[$frequency]['months'] ?? 1)->toDateString();

        $this->addExtension($contract, $row->type, $shortfall, $due, 'باقي القسط رقم ' . $row->sequence, $promisedAt);

        $row->amount = round((float) $row->paid_amount, 2);
        $row->status = 'paid';
        $row->paid_at = $row->paid_at ?: now();
        $row->save();
    }

    private function addExtension(AgriContract $contract, string $type, float $amount, string $due, string $note, ?string $promisedAt = null): void
    {
        AgriInstallment::create([
            'agri_contract_id' => $contract->id,
            'type' => $type,
            'sequence' => (int) AgriInstallment::where('agri_contract_id', $contract->id)->max('sequence') + 1,
            'due_date' => $due,
            'amount' => $amount,
            'paid_amount' => 0,
            'status' => 'pending',
            'is_extension' => true,
            'promised_at' => $promisedAt ? Carbon::parse($promisedAt) : null,
            'note' => $note,
        ]);
    }

    private function nextNumber(): string
    {
        $count = AgriContract::withTrashed()->count() + 1;
        return 'AGRI-' . now()->format('Y') . '-' . str_pad((string) $count, 5, '0', STR_PAD_LEFT);
    }
}