<?php

namespace App\Services;

use App\Models\AgriContract;
use App\Models\AgriContractCrop;
use App\Models\AgriContractPlot;
use App\Models\AgriContractRefund;
use App\Models\AgriContractService;
use App\Models\AgriInstallment;
use App\Models\AgriInstallmentPayment;
use App\Models\AgriLandReturn;
use App\Models\AgriLocation;
use App\Models\AgriRefundInstallment;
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
    private const REOWED_NOTE = 'قسط مقابل مبلغ مسترد للعميل';
    public const RESCHEDULED_NOTE = 'أعيدت جدولته';

    public const RELATIONS = [
        'customer', 'salesRepresentative', 'branch', 'treasury', 'currency', 'plots.location',
        'plots.crops.product', 'services.service', 'installments.payments.createdByActor',
        'refunds.treasury', 'refunds.createdByActor', 'refundInstallments', 'landReturns.location',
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
                // القطعة خرجت من المخزن
                AgriLandReturn::where('agri_location_id', $p['location_id'])->where('plot_number', $p['plot_number'])
                    ->where('status', 'in_store')->update(['status' => 'sold', 'resold_contract_id' => $contract->id]);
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

            $active = $this->bookedPlots($locationId);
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

    /** القطع المحجوزة فعلاً في المكان (الراجعة للمخزن مش محسوبة) */
    private function bookedPlots(int $locationId)
    {
        return AgriContractPlot::where('agri_location_id', $locationId)->whereNull('returned_at')
            ->whereHas('contract', fn ($q) => $q->withoutGlobalScope('branch')->where('status', 'active'));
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
            $plan['rows'] = $this->customRows($custom, $remaining, $start->toDateString());
            return $plan;
        }

        $plan['rows'] = $this->splitRows($remaining, $count, $first, $cfg['months']);
        return $plan;
    }

    /** جدول كتبه المستخدم: القيم موجبة، التواريخ بالترتيب، والمجموع مظبوط */
    private function customRows(array $custom, float $total, string $notBefore): array
    {
        $rows = [];
        foreach ($custom as $row) {
            $date = Carbon::parse($row['due_date'])->toDateString();
            $amount = round((float) $row['amount'], 2);
            if ($amount <= 0 || $date < $notBefore) {
                throw new RuntimeException('راجع جدول الأقساط: القيم أكبر من صفر والتواريخ بالترتيب');
            }
            $notBefore = $date;
            $rows[] = ['due_date' => $date, 'amount' => $amount];
        }
        if (abs(array_sum(array_column($rows, 'amount')) - $total) > 0.005) {
            throw new RuntimeException("مجموع الأقساط يجب أن يساوي {$total}");
        }
        return $rows;
    }

    /** تقسيم متساوي بالقرش، وآخر قسط ياخد الفرق */
    private function splitRows(float $total, int $count, Carbon $first, int $months): array
    {
        $cents = (int) round($total * 100);
        if ($count < 1 || $cents < $count) {
            throw new RuntimeException('المبلغ المتبقي أصغر من أن يقسم على هذا العدد');
        }
        $base = intdiv($cents, $count);
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'due_date' => $first->copy()->addMonthsNoOverflow($i * $months)->toDateString(),
                'amount' => ($i === $count - 1 ? $cents - $base * ($count - 1) : $base) / 100,
            ];
        }
        return $rows;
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
            if ($contract->land_return_info) {
                throw new RuntimeException('فيه ارتجاع أرض مفتوح على العقد، كمّل الصرف أو أوقفه الأول');
            }
            $this->accounting->reverseContract($contract);
            foreach ($contract->landReturns()->where('status', '!=', 'cancelled')->pluck('plan_no')->unique() as $planNo) {
                $this->accounting->reverseLandReturn($contract, (int) $planNo);
            }
            // لو العقد كان واخد قطعة من المخزن ترجع له
            AgriLandReturn::where('resold_contract_id', $contract->id)->where('status', 'sold')
                ->update(['status' => 'in_store', 'resold_contract_id' => null]);
            $contract->update(['status' => 'cancelled', 'refund_closes_contract' => false]);
            $contract->installments()->where('status', '!=', 'cancelled')->update(['status' => 'cancelled']);
            return $contract->fresh(self::RELATIONS);
        });
    }

    /**
     * إعادة جدولة المتبقي من خطة (محاصيل أو خدمات).
     * المحصل بيفضل زي ما هو، والأقساط القديمة مابتتمسحش علشان الدفعات مربوطة بيها.
     */
    public function reschedule(int $contractId, array $data): AgriContract
    {
        return DB::transaction(function () use ($contractId, $data) {
            $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
            if ($contract->status !== 'active') {
                throw new RuntimeException('العقد غير نشط');
            }
            if ($contract->refund_closes_contract) {
                throw new RuntimeException('العقد في مرحلة الاسترجاع، ومينفعش يتجدول');
            }

            $type = $data['type'];
            $open = AgriInstallment::where('agri_contract_id', $contract->id)
                ->where('type', $type)
                ->whereNotIn('status', ['paid', 'cancelled'])
                ->lockForUpdate()->get()
                ->filter(fn ($i) => $i->remaining() > 0.005);

            $total = round((float) $open->sum(fn ($i) => $i->remaining()), 2);
            if ($total <= 0) {
                throw new RuntimeException('مفيش مبلغ متبقي للجدولة');
            }

            // التحقق من الجدول الجديد قبل أي تعديل: المجموع لازم يساوي المتبقي
            $rows = $this->customRows($data['schedule'], $total, now()->toDateString());

            $reason = trim((string) ($data['reason'] ?? ''));
            $stamp = self::RESCHEDULED_NOTE . ' ' . now()->toDateString() . ($reason !== '' ? "، {$reason}" : '');

            foreach ($open as $old) {
                $paid = round((float) $old->paid_amount, 2);
                // ملاحظة قسط المسترد لازم تفضل، disburse بيدور بيها
                if ($old->note !== self::REOWED_NOTE) {
                    $old->note = $paid > 0 ? "{$stamp} (كانت قيمته {$old->amount})" : $stamp;
                }
                if ($paid > 0) {
                    // اتدفع منه جزء: يتقفل على المدفوع والباقي يدخل الجدول الجديد
                    $old->amount = $paid;
                    $old->status = 'paid';
                    $old->paid_at = $old->paid_at ?: now();
                } else {
                    $old->status = 'cancelled';
                }
                $old->save();
            }

            $sequence = (int) AgriInstallment::where('agri_contract_id', $contract->id)->max('sequence');
            foreach ($rows as $row) {
                AgriInstallment::create($row + [
                    'agri_contract_id' => $contract->id,
                    'type' => $type,
                    'sequence' => ++$sequence,
                    'paid_amount' => 0,
                    'status' => 'pending',
                    'note' => $reason !== '' ? "جدولة جديدة: {$reason}" : 'جدولة جديدة',
                ]);
            }

            // handleShortfall بيعتمد على نظام الدفع في تحديد موعد قسط التمديد
            $contract->update([
                $type === 'services' ? 'services_payment_frequency' : 'payment_frequency' => $data['frequency'],
            ]);

            return $contract->fresh(self::RELATIONS);
        });
    }

    /** رد مبلغ مرة واحدة بدون خطة */
    public function refund(int $contractId, float $amount, ?string $notes = null, ?int $createdBy = null, array $payment = []): AgriContract
    {
        return DB::transaction(function () use ($contractId, $amount, $notes, $createdBy, $payment) {
            $contract = $this->lockRefundable($contractId);
            $available = round($this->refundable($contract) - $this->plannedRefund($contract), 2);
            $amount = round($amount, 2);
            if ($amount <= 0 || $amount > $available) {
                throw new RuntimeException("قيمة الرد يجب ألا تتجاوز {$available}");
            }
            $this->disburse($contract, $amount, $payment, $notes, $createdBy);

            return $contract->fresh(self::RELATIONS);
        });
    }

    /**
     * خطة استرجاع بالأقساط، وليها 3 حالات:
     * - closes_contract: الأرض كلها ترجع للمخزن، التحصيل يقف، والعقد يتقفل بعد آخر قسط يتصرف.
     * - plots: قطع محددة (أو جزء من قطعة) ترجع للمخزن وباقي العقد يكمل بأقساط أقل.
     * - من غير الاتنين: رد فلوس بس من غير أرض، والمبلغ يرجع مديونية على العميل.
     * المبلغ الراجع بيحدده المستخدم، من صفر لحد كل اللي العميل دفعه.
     */
    public function createRefundPlan(int $contractId, array $data): AgriContract
    {
        return DB::transaction(function () use ($contractId, $data) {
            $contract = $this->lockRefundable($contractId);
            if ($this->plannedRefund($contract) > 0) {
                throw new RuntimeException('فيه خطة استرجاع مفتوحة على العقد');
            }

            $closes = (bool) ($data['closes_contract'] ?? false);
            $land = $closes || !empty($data['plots']);
            $refundable = $this->refundable($contract);
            $total = round((float) $data['amount'], 2);
            if ($total < 0 || $total > $refundable || (!$land && $total <= 0)) {
                throw new RuntimeException("قيمة الاسترجاع يجب ألا تتجاوز {$refundable}");
            }

            $rows = [];
            if ($total > 0 && !empty($data['schedule'])) {
                $rows = $this->customRows($data['schedule'], $total, '1970-01-01');
            } elseif ($total > 0) {
                $months = self::FREQUENCIES[$data['frequency'] ?? 'monthly']['months'] ?? 1;
                $first = Carbon::parse($data['first_due_date'] ?? now())->startOfDay();
                $rows = $this->splitRows($total, (int) ($data['count'] ?? 1), $first, $months);
            }

            $planNo = max((int) $contract->refundInstallments()->max('plan_no'), (int) $contract->landReturns()->max('plan_no')) + 1;
            $sequence = (int) $contract->refundInstallments()->max('sequence');
            foreach ($rows as $row) {
                AgriRefundInstallment::forceCreate($row + [
                    'agri_contract_id' => $contract->id, 'plan_no' => $planNo, 'sequence' => ++$sequence, 'paid_amount' => 0, 'status' => 'pending',
                ]);
            }
            $contract->update(['refund_closes_contract' => $closes, 'refund_reason' => $data['reason'] ?? null]);
            if ($land) {
                $this->returnLand($contract, $planNo, $total, $data);
                if (!$rows) {
                    return $this->finishLandReturn($contract);
                }
            }

            return $contract->fresh(self::RELATIONS);
        });
    }

    /**
     * الأرض تروح المخزن فوراً، والخصم يتسجل على العميل، والأقساط المتبقية تقل بقيمة الأرض.
     *
     * الخصم = المتبقي على العميل + الراجع له، وبحد أقصى قيمة الأرض الراجعة.
     * الجزء الراجع من الخصم بيتقابل مع سندات الصرف، والباقي بينزل من الأقساط.
     */
    private function returnLand(AgriContract $contract, int $planNo, float $refund, array $data): void
    {
        $closes = (bool) $contract->refund_closes_contract;
        $plots = $contract->plots()->whereNull('returned_at')->with('crops.product')->lockForUpdate()->get()->keyBy('id');
        if ($plots->isEmpty()) {
            throw new RuntimeException('كل أرض العقد راجعة بالفعل');
        }

        $pieces = $closes
            ? $plots->map(fn ($plot) => $this->piece($plot, $this->cropParts($plot, (float) $plot->feddan)))->values()->all()
            : $this->selectedPieces($plots, $data['plots'], $refund);
        $values = array_column($pieces, 'value');

        $open = AgriInstallment::where('agri_contract_id', $contract->id)
            ->when(!$closes, fn ($q) => $q->where('type', 'crops'))
            ->whereNotIn('status', ['paid', 'cancelled'])->orderBy('sequence')->lockForUpdate()->get()
            ->filter(fn ($i) => $i->remaining() > 0)->values();
        $owed = round((float) $open->sum(fn ($i) => $i->remaining()), 2);
        $value = $closes ? (float) $contract->grand_total : round(array_sum($values), 2);
        $discount = round(min($value, $owed + $refund), 2);

        $cuts = $this->cutInstallments($open, max(0, round($discount - $refund, 2)));
        $discounts = $this->shares($discount, $values);
        $refunds = $closes ? $this->shares($refund, $values) : array_column($pieces, 'refund');

        foreach ($pieces as $i => $piece) {
            $plot = $piece['plot'];
            AgriLandReturn::create([
                'agri_contract_id' => $contract->id, 'agri_contract_plot_id' => $plot->id, 'agri_location_id' => $plot->agri_location_id,
                'plan_no' => $planNo, 'plot_number' => $piece['number'], 'feddan' => $piece['feddan'], 'value' => $piece['value'],
                'refund_amount' => $refunds[$i], 'discount' => $discounts[$i], 'crops' => $piece['crops'], 'closes_contract' => $closes,
                'status' => 'in_store', 'return_date' => now()->toDateString(), 'reason' => $data['reason'] ?? null, 'created_by' => $data['created_by'] ?? null,
            ]);
            if ($piece['crops']) {
                $this->resizePlot($plot, $piece['crops'], -1);
            } else {
                $plot->forceFill(['returned_at' => now()])->save();
            }
        }

        $contract->land_return_info = ['plan_no' => $planNo, 'discount' => $discount, 'cuts' => $cuts];
        if (!$closes) {
            $this->shiftTotals($contract, -$discount);
        }
        $contract->save();
        $this->accounting->postLandReturn($contract, $planNo, $discount, $this->describePieces($pieces));
    }

    /** "قطعة 5 (قمح 3 فدان، برسيم 2 فدان)" علشان القيد يبقى مفهوم لوحده */
    private function describePieces(array $pieces): string
    {
        $text = collect($pieces)->map(function ($piece) {
            $parts = collect($piece['crops'])->pluck('feddan', 'id');
            $crops = $piece['plot']->crops
                ->filter(fn ($c) => $piece['crops'] ? $parts->has($c->id) : (float) $c->feddan > self::EPS)
                ->map(fn ($c) => trim($c->product?->name . ' ' . (float) ($parts[$c->id] ?? $c->feddan) . ' فدان'));
            return "قطعة {$piece['plot']->plot_number} (" . $crops->implode('، ') . ')';
        })->implode('، ');

        return \Illuminate\Support\Str::limit($text, 150);
    }

    /** القطع اللي المستخدم اختارها، وكل قطعة بالفدادين والفلوس الراجعة عنها */
    private function selectedPieces($plots, array $input, float $refund): array
    {
        $pieces = [];
        foreach ($input as $row) {
            $plot = $plots->pull((int) $row['id']) ?? throw new RuntimeException('قطعة مش موجودة في العقد أو راجعة بالفعل');
            $piece = $this->piece($plot, empty($row['crops'])
                ? $this->cropParts($plot, (float) ($row['feddan'] ?? 0))
                : $this->chosenCrops($plot, $row['crops']));
            $piece['refund'] = round((float) $row['refund_amount'], 2);
            if ($piece['refund'] > $piece['value'] + 0.005) {
                throw new RuntimeException("الراجع عن قطعة {$plot->plot_number} أكبر من قيمتها ({$piece['value']})");
            }
            $pieces[] = $piece;
        }
        if ($plots->isEmpty() && !array_filter($pieces, fn ($p) => $p['crops'])) {
            throw new RuntimeException('اخترت كل أرض العقد، استخدم "إلغاء العقد كله"');
        }
        if (abs(array_sum(array_column($pieces, 'refund')) - $refund) > 0.005) {
            throw new RuntimeException('مجموع الراجع عن القطع لازم يساوي مبلغ الاسترجاع');
        }
        return $pieces;
    }

    /** المحاصيل اللي المستخدم اختارها من القطعة، وكل محصول بالفدادين الراجعة منه: [crop_id => feddan] */
    private function chosenCrops(AgriContractPlot $plot, array $input): array
    {
        $crops = $plot->crops->keyBy('id');
        $parts = [];
        foreach ($input as $row) {
            $crop = $crops->pull((int) $row['id']) ?? throw new RuntimeException("محصول مش موجود في قطعة {$plot->plot_number} أو متكرر");
            $feddan = round((float) $row['feddan'], 3);
            if ($feddan <= 0 || $feddan > (float) $crop->feddan + self::EPS) {
                throw new RuntimeException("الفدادين الراجعة من {$crop->product?->name} في قطعة {$plot->plot_number} من صفر إلى " . (float) $crop->feddan);
            }
            $parts[$crop->id] = $feddan;
        }
        return $parts;
    }

    /** من غير اختيار محاصيل: الفدادين بتتوزع على محاصيل القطعة بالنسبة */
    private function cropParts(AgriContractPlot $plot, float $feddan): array
    {
        $size = (float) $plot->feddan;
        if ($feddan <= 0 || $feddan > $size + self::EPS) {
            throw new RuntimeException("الفدادين الراجعة من قطعة {$plot->plot_number} من صفر إلى {$size}");
        }
        $crops = $plot->crops->filter(fn ($c) => (float) $c->feddan > self::EPS)->values();
        if ($size - $feddan <= self::EPS) {
            return $crops->mapWithKeys(fn ($c) => [$c->id => (float) $c->feddan])->all();
        }
        $left = round($feddan, 3);
        $parts = [];
        foreach ($crops as $i => $crop) {
            $part = $i === $crops->count() - 1 ? round($left, 3) : round((float) $crop->feddan * $feddan / $size, 3);
            $left -= $part;
            $parts[$crop->id] = $part;
        }
        return array_filter($parts, fn ($part) => $part > 0);
    }

    /** قطعة كاملة (crops = null) أو جزء منها. القيمة من سعر كل محصول راجع، مش من متوسط القطعة */
    private function piece(AgriContractPlot $plot, array $parts): array
    {
        $size = (float) $plot->feddan;
        $feddan = round(array_sum($parts), 3);
        if ($size - $feddan <= self::EPS) {
            return [
                'plot' => $plot, 'number' => $plot->plot_number, 'feddan' => $size, 'crops' => null,
                'value' => round((float) $plot->crops->sum(fn ($c) => (float) $c->total_price), 2),
            ];
        }

        $crops = [];
        foreach ($plot->crops->whereIn('id', array_keys($parts)) as $crop) {
            $part = $parts[$crop->id];
            // المحصول كله راجع ياخد سعره كامل من غير فروق تقريب
            $whole = (float) $crop->feddan - $part <= self::EPS;
            $crops[] = [
                'id' => $crop->id,
                'feddan' => $whole ? (float) $crop->feddan : $part,
                'total_price' => $whole ? (float) $crop->total_price : round((float) $crop->total_price * $part / (float) $crop->feddan, 2),
            ];
        }
        $feddan = round(array_sum(array_column($crops, 'feddan')), 3);

        // الجزء الراجع بياخد رقم لوحده علشان يتحجز بيه: 5/1 ثم 5/2
        for ($n = 1; ; $n++) {
            $number = "{$plot->plot_number}/{$n}";
            if (!AgriLandReturn::where('agri_location_id', $plot->agri_location_id)->where('plot_number', $number)->exists()
                && !$this->bookedPlots((int) $plot->agri_location_id)->where('plot_number', $number)->exists()) {
                break;
            }
        }

        return [
            'plot' => $plot, 'number' => $number, 'feddan' => $feddan, 'crops' => $crops,
            'value' => round(array_sum(array_column($crops, 'total_price')), 2),
        ];
    }

    /** direction: -1 يخصم الجزء الراجع من القطعة، +1 يرجعه */
    private function resizePlot(AgriContractPlot $plot, array $crops, int $direction): void
    {
        foreach ($crops as $part) {
            $crop = AgriContractCrop::where('agri_contract_plot_id', $plot->id)->findOrFail($part['id']);
            $crop->update([
                'feddan' => round((float) $crop->feddan + $direction * $part['feddan'], 3),
                'total_price' => round((float) $crop->total_price + $direction * $part['total_price'], 2),
            ]);
        }
        $plot->update(['feddan' => round((float) $plot->feddan + $direction * array_sum(array_column($crops, 'feddan')), 3)]);
    }

    /** returned_total بيحتفظ باللي نزل، فإجمالي العقد الأصلي = grand_total + returned_total */
    private function shiftTotals(AgriContract $contract, float $delta): void
    {
        foreach (['crops_total' => $delta, 'grand_total' => $delta, 'returned_total' => -$delta] as $column => $value) {
            $contract->{$column} = round((float) $contract->{$column} + $value, 2);
        }
    }

    /** توزيع مبلغ على صفوف بنسبة أوزانها، بالقرش ومن غير فروق */
    private function shares(float $total, array $weights): array
    {
        $cents = (int) round($total * 100);
        $weights = array_map(fn ($w) => (int) round($w * 100), array_values($weights));
        $sum = array_sum($weights);
        if ($sum <= 0) {
            $weights = array_fill(0, count($weights), 1);
            $sum = count($weights);
        }
        if ($cents === $sum) {
            return array_map(fn ($w) => $w / 100, $weights);
        }
        $parts = array_map(fn ($w) => (int) floor($w / $sum * $cents), $weights);
        $left = $cents - array_sum($parts);
        for ($i = count($parts) - 1; $left > 0; $i = $i > 0 ? $i - 1 : count($parts) - 1) {
            if ($weights[$i] > 0) {
                $parts[$i]++;
                $left--;
            }
        }
        return array_map(fn ($p) => $p / 100, $parts);
    }

    /** تنزيل قيمة الأرض من كل الأقساط المفتوحة بنفس النسبة. بيرجع اللي اتعمل علشان يتعكس لو الارتجاع وقف */
    private function cutInstallments($open, float $total): array
    {
        if ($total <= 0 || $open->isEmpty()) {
            return [];
        }
        $cuts = [];
        foreach ($this->shares($total, $open->map(fn ($i) => $i->remaining())->all()) as $i => $cut) {
            if ($cut <= 0) {
                continue;
            }
            $row = $open[$i];
            $closed = $row->remaining() - $cut < 0.005;
            $cuts[] = ['id' => $row->id, 'cut' => $cut, 'closed' => $closed && (float) $row->paid_amount <= 0];
            if ($closed && (float) $row->paid_amount <= 0) {
                $row->status = 'cancelled';
            } else {
                $row->amount = round((float) $row->amount - $cut, 2);
                if ($closed) {
                    $row->status = 'paid';
                    $row->paid_at = $row->paid_at ?: now();
                }
            }
            $row->save();
        }
        return $cuts;
    }

    private function restoreInstallments(AgriContract $contract, array $cuts): void
    {
        $lost = 0.0;
        foreach ($cuts as $cut) {
            $row = AgriInstallment::where('agri_contract_id', $contract->id)->whereKey($cut['id'])->lockForUpdate()->first();
            if (!$row || ($row->status === 'cancelled' && !$cut['closed'])) {
                $lost += $cut['cut']; // اتجدول بعد الارتجاع
                continue;
            }
            if (!$cut['closed']) {
                $row->amount = round((float) $row->amount + $cut['cut'], 2);
            }
            $row->status = (float) $row->paid_amount > 0 ? 'partial' : 'pending';
            $row->paid_at = null;
            $row->save();
        }
        if ($lost > 0.005) {
            $this->addExtension($contract, 'crops', round($lost, 2), now()->addMonth()->toDateString(), 'باقي قيمة أرض رجعت للعميل');
        }
    }

    /** الصرف خلص: عقد الأرض الراجعة كلها يتقفل، والجزئي يكمل عادي */
    private function finishLandReturn(AgriContract $contract): AgriContract
    {
        $contract->update([
            'land_return_info' => null,
            'refund_closes_contract' => false,
            'status' => $contract->refund_closes_contract ? 'cancelled' : 'active',
        ]);
        return $contract->fresh(self::RELATIONS);
    }

    /** إيقاف الارتجاع: القطع ترجع من المخزن للعقد، والخصم يتعكس، والأقساط ترجع لقيمتها */
    private function undoLandReturn(AgriContract $contract): void
    {
        $info = $contract->land_return_info;
        $returns = $contract->landReturns()->where('plan_no', $info['plan_no'])->where('status', '!=', 'cancelled')->lockForUpdate()->get();
        foreach ($returns as $return) {
            $location = AgriLocation::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($return->agri_location_id);
            $booked = $this->bookedPlots($location->id);
            if ($return->status !== 'in_store'
                || (clone $booked)->where('plot_number', $return->plot_number)->exists()
                || (float) $booked->sum('feddan') + (float) $return->feddan > (float) $location->total_feddan + self::EPS) {
                throw new RuntimeException("قطعة {$return->plot_number} اتحجزت في عقد تاني، كمّل صرف الخطة");
            }
            $plot = $contract->plots()->whereKey($return->agri_contract_plot_id)->firstOrFail();
            if ($return->crops) {
                $this->resizePlot($plot, $return->crops, 1);
            } else {
                $plot->forceFill(['returned_at' => null])->save();
            }
            $return->update(['status' => 'cancelled']);
        }

        $this->restoreInstallments($contract, $info['cuts']);
        if (!$contract->refund_closes_contract) {
            $this->shiftTotals($contract, (float) $info['discount']);
        }
        $contract->land_return_info = null;
        $contract->save();
        $this->accounting->reverseLandReturn($contract, (int) $info['plan_no']);

        // اللي اتصرف فعلاً يرجع مديونية على العميل
        $this->reowe($contract, round((float) $contract->refundInstallments()->where('plan_no', $info['plan_no'])->sum('paid_amount'), 2));
    }

    /** صرف قسط استرجاع للعميل، كامل أو جزء منه */
    public function payRefundInstallment(int $contractId, int $rowId, float $amount, array $payment, ?string $notes = null, ?int $createdBy = null): AgriContract
    {
        return DB::transaction(function () use ($contractId, $rowId, $amount, $payment, $notes, $createdBy) {
            $contract = $this->lockRefundable($contractId);
            $row = $contract->refundInstallments()->whereKey($rowId)->lockForUpdate()->firstOrFail();
            if (!in_array($row->status, AgriRefundInstallment::OPEN, true)) {
                throw new RuntimeException('قسط الاسترجاع ده مقفول');
            }
            $amount = round($amount, 2);
            if ($amount <= 0 || $amount > $row->remaining()) {
                throw new RuntimeException('قيمة الصرف يجب أن تكون بين صفر والمتبقي على القسط');
            }

            $this->disburse($contract, $amount, $payment, $notes, $createdBy, $row);

            $row->paid_amount = round((float) $row->paid_amount + $amount, 2);
            $done = $row->remaining() <= 0.005;
            $row->status = $done ? 'paid' : 'partial';
            $row->paid_at = $done ? now() : null;
            $row->save();

            if ($this->plannedRefund($contract) <= 0.005) {
                if ($contract->land_return_info) {
                    return $this->finishLandReturn($contract);
                }
                // خطط قديمة من قبل ارتجاع الأرض
                if ($contract->refund_closes_contract) {
                    return $this->cancel($contract->id);
                }
            }

            return $contract->fresh(self::RELATIONS);
        });
    }

    /** إيقاف الخطة: اللي اتصرف بيفضل مسجل، والباقي بيتلغي والعقد يرجع طبيعي */
    public function cancelRefundPlan(int $contractId): AgriContract
    {
        return DB::transaction(function () use ($contractId) {
            $contract = $this->lockRefundable($contractId);
            $open = $contract->refundInstallments()->whereIn('status', AgriRefundInstallment::OPEN)->lockForUpdate()->get();
            if ($open->isEmpty()) {
                throw new RuntimeException('مفيش خطة استرجاع مفتوحة');
            }
            if ($contract->land_return_info) {
                $this->undoLandReturn($contract);
            }
            foreach ($open as $row) {
                $paid = (float) $row->paid_amount;
                $row->update($paid > 0 ? ['amount' => $paid, 'status' => 'paid', 'paid_at' => now()] : ['status' => 'cancelled']);
            }
            $contract->update(['refund_closes_contract' => false]);

            return $contract->fresh(self::RELATIONS);
        });
    }

    private function lockRefundable(int $contractId): AgriContract
    {
        $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
        if ($contract->status !== 'active' || !$contract->treasury_id) {
            throw new RuntimeException('لا يمكن رد مبلغ لهذا العقد');
        }
        return $contract;
    }

    /** المحصل اللي لسه مارجعش للعميل */
    private function refundable(AgriContract $contract): float
    {
        return round((float) $contract->paid_amount - (float) $contract->refunds()->sum('amount'), 2);
    }

    private function plannedRefund(AgriContract $contract): float
    {
        $open = $contract->refundInstallments()->whereIn('status', AgriRefundInstallment::OPEN);
        return round((float) (clone $open)->sum('amount') - (float) $open->sum('paid_amount'), 2);
    }

    /** خروج الفلوس من الخزنة + القيد. من غير أرض راجعة المبلغ بيرجع مديونية على أقساط العميل */
    private function disburse(AgriContract $contract, float $amount, array $payment, ?string $notes, ?int $createdBy, ?AgriRefundInstallment $row = null): void
    {
        $receipt = trim((string) ($payment['receipt_number'] ?? ''));
        if ($receipt === '') {
            $receipt = sprintf('%s-R%02d', $contract->contract_number, $contract->refunds()->withTrashed()->count() + 1);
        } elseif (AgriContractRefund::where('receipt_number', $receipt)->exists()) {
            throw new RuntimeException("رقم سند الصرف {$receipt} مستخدم قبل كده");
        }
        $details = AgriPayment::details(['receipt_number' => $receipt] + $payment, $amount);
        $method = $details['method'];
        unset($details['method']);

        $treasury = Treasury::lockForUpdate()->findOrFail($contract->treasury_id);
        $this->ledger->initializeTreasuryAccount($treasury);
        if ((float) $treasury->balance + 0.005 < $amount) {
            throw new RuntimeException('رصيد الخزنة لا يكفي');
        }

        $refund = AgriContractRefund::create($details + [
            'agri_contract_id' => $contract->id, 'agri_refund_installment_id' => $row?->id, 'treasury_id' => $treasury->id,
            'payment_method' => $method, 'amount' => $amount, 'refunded_at' => now(), 'notes' => $notes, 'created_by' => $createdBy,
        ]);
        $treasury->decrement('balance', $amount);
        $refund->setRelation('contract', $contract->loadMissing('customer'));
        $refund->setRelation('treasury', $treasury);
        $this->accounting->postRefund($refund);

        // في ارتجاع الأرض المبلغ ده داخل في الخصم اللي اتسجل وقت الارتجاع
        if (!$row || !$contract->land_return_info) {
            $this->reowe($contract, $amount);
        }
    }

    /** مبلغ خرج للعميل يرجع مستحق على أقساطه، من آخر قسط مدفوع */
    private function reowe(AgriContract $contract, float $left): void
    {
        $paidRows = AgriInstallment::where('agri_contract_id', $contract->id)
            ->where('paid_amount', '>', 0)->orderByDesc('sequence')->lockForUpdate()->get();
        foreach ($paidRows as $paid) {
            if ($left <= 0.005) {
                break;
            }
            $reverse = min($left, (float) $paid->paid_amount);
            $paid->paid_amount = round((float) $paid->paid_amount - $reverse, 2);
            $left = round($left - $reverse, 2);
            $paid->status = $paid->paid_amount > 0 ? 'partial' : 'pending';
            if ($paid->paid_amount <= 0) {
                $paid->paid_at = null;
            }
            $paid->save();
        }

        // الباقي خارج من المقدم: يرجع كقسط مستحق على نفس الخطة
        $reowed = (float) AgriInstallment::where('agri_contract_id', $contract->id)
            ->where('type', 'services')->where('note', self::REOWED_NOTE)->sum('amount');
        $servicesPart = min($left, max(0, round((float) $contract->services_down_amount - $reowed, 2)));
        foreach (['services' => $servicesPart, 'crops' => round($left - $servicesPart, 2)] as $type => $value) {
            if ($value <= 0.005) {
                continue;
            }
            $existing = AgriInstallment::where('agri_contract_id', $contract->id)->where('type', $type)
                ->where('note', self::REOWED_NOTE)->where('status', 'pending')->first();
            $existing
                ? $existing->update(['amount' => round((float) $existing->amount + $value, 2)])
                : $this->addExtension($contract, $type, $value, now()->addMonth()->toDateString(), self::REOWED_NOTE);
        }
    }

    /** تحصيل على قسط. طريقة "آجل" = تأجيل بموعد جديد بدون تحصيل. */
    public function payInstallment(int $contractId, int $installmentId, float $amount, array $payment, ?string $promisedAt = null, ?string $notes = null, ?int $createdBy = null): AgriContract
    {
        return DB::transaction(function () use ($contractId, $installmentId, $amount, $payment, $promisedAt, $notes, $createdBy) {
            $contract = AgriContract::lockForUpdate()->findOrFail($contractId);
            if ($contract->status !== 'active') {
                throw new RuntimeException('العقد غير نشط');
            }
            if ($contract->refund_closes_contract) {
                throw new RuntimeException('العقد في مرحلة الاسترجاع، والتحصيل موقوف عليه');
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

    /** ترقيم مستقل لكل شركة. قفل صف الشركة بيمنع عقدين ياخدوا نفس الرقم في نفس اللحظة */
    private function nextNumber(): string
    {
        $user = auth()->user();
        $tenantId = $user?->tenant_id
            ?: (app()->bound('currentTenantId') ? app('currentTenantId') : (($user?->super_admin ?? false) ? request()->input('tenant_id') : null));
        if ($tenantId) {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->value('id');
        }

        $prefix = 'AGRI-' . now()->format('Y') . '-';
        // Every branch and soft-deleted contracts count: their numbers are taken.
        $last = AgriContract::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('contract_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(contract_number) DESC')->orderByDesc('contract_number')
            ->value('contract_number');
        $next = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}