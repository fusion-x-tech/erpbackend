<?php

namespace App\Services;

use App\Models\AgriContract;
use App\Models\AgriContractRefund;
use App\Models\AgriInstallment;
use App\Models\AgriInstallmentPayment;
use App\Models\AgriRefundInstallment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * تقرير الأقساط بجزئيه:
 * collect = أقساط على العملاء، refund = دفعات استرجاع مستحقة للعملاء
 *
 * فلتر التاريخ: المتأخر والقادم والكل بتاريخ الاستحقاق،
 * أما paid فهو سندات فعلية (تحصيل أو صرف) بتاريخ حركة الفلوس نفسها.
 */
class AgriInstallmentReportService
{
    public const SIDES = ['collect', 'refund'];
    public const STATUSES = ['overdue', 'upcoming', 'paid', 'all'];

    /** أعمار التأخير: أقصى عدد أيام في كل فئة */
    public const AGING = ['d30' => 30, 'd60' => 60, 'd90' => 90, 'older' => null];

    private const REMAINING = '(amount - paid_amount)';
    private const ZERO = ['count' => 0, 'amount' => 0.0, 'paid' => 0.0, 'remaining' => 0.0];

    public function report(array $f): array
    {
        $f['side'] ??= 'collect';
        $status = $f['status'] ?? 'overdue';
        $page = (int) ($f['page'] ?? 1);
        $perPage = (int) ($f['per_page'] ?? 50);

        // استعلام واحد لكل جزء بيرجع القادم وكل أعمار التأخير مرة واحدة
        $open = [];
        foreach (self::SIDES as $side) {
            $open[$side] = $this->openTotals(['side' => $side] + $f);
        }
        $mine = $open[$f['side']];
        $methods = $this->voucherTotals($f);

        $tabs = [
            'overdue' => $mine['overdue'],
            'upcoming' => $mine['upcoming'],
            'paid' => $this->sum(array_values($methods)),
            'all' => $this->sum([$mine['overdue'], $mine['upcoming'], $this->totals($this->settled($this->schedule($f)))]),
        ];

        if ($status === 'paid') {
            $totals = isset($f['method']) ? ($methods[$f['method']] ?? self::ZERO) : $tabs['paid'];
            $date = $this->voucherDate($f);
            $items = $this->vouchers($f)
                ->when($f['method'] ?? null, fn ($q, $method) => $q->where(fn ($w) => $w->where('payment_method', $method)
                    ->when($method === 'cash', fn ($c) => $c->orWhereNull('payment_method')->orWhere('payment_method', ''))))
                ->when(($f['sort'] ?? 'date') === 'amount', fn ($q) => $q->orderByDesc('amount'))
                ->orderByDesc($date)->orderByDesc('id')->forPage($page, $perPage)->get();
            $rows = $this->voucherRows($items, $f['side']);
        } else {
            $aging = $status === 'overdue' ? ($f['aging'] ?? null) : null;
            $totals = $aging ? $mine['aging'][$aging] : $tabs[$status];
            $items = $this->scheduleFor($f, $status, $aging)
                ->when(($f['sort'] ?? 'date') === 'amount', fn ($q) => $q->orderByRaw(self::REMAINING . ' DESC'))
                ->orderBy('due_date')->orderBy('id')->forPage($page, $perPage)->get();
            $rows = $this->scheduleRows($items, $f['side']);
        }

        return [
            'sides' => array_map(fn ($o) => ['overdue' => $o['overdue'], 'upcoming' => $o['upcoming']], $open),
            'tabs' => $tabs,
            'aging' => array_map(fn ($key, $t) => ['key' => $key, 'count' => $t['count'], 'remaining' => $t['remaining']], array_keys($mine['aging']), $mine['aging']),
            'methods' => array_map(fn ($key, $t) => ['key' => $key, 'count' => $t['count'], 'amount' => $t['amount']], array_keys($methods), $methods),
            'totals' => $totals,
            'rows' => $rows,
            'pagination' => [
                'current_page' => $page, 'last_page' => max(1, (int) ceil($totals['count'] / $perPage)),
                'total' => $totals['count'], 'per_page' => $perPage,
            ],
        ];
    }

    // ---------- جدول الأقساط (بتاريخ الاستحقاق) ----------

    private function schedule(array $f): Builder
    {
        $refund = $f['side'] === 'refund';
        $query = ($refund ? AgriRefundInstallment::query() : AgriInstallment::query())
            ->where('status', '!=', 'cancelled')
            ->whereIn('agri_contract_id', $this->contracts($f)->select('id'))
            ->when(!$refund && !empty($f['type']), fn ($q) => $q->where('type', $f['type']));

        return $this->between($query, 'due_date', $f);
    }

    private function settled(Builder $query): Builder
    {
        return $query->where('paid_amount', '>', 0)->whereRaw(self::REMAINING . ' <= 0.005');
    }

    /** المستحق من العقود الشغالة بس */
    private function open(Builder $query, string $side): Builder
    {
        $contracts = $side === 'refund' ? AgriContract::query()->where('status', 'active') : AgriContract::query()->collectible();
        return $query->whereRaw(self::REMAINING . ' > 0.005')->whereIn('agri_contract_id', $contracts->select('id'));
    }

    /** القسط المتأجل بموعد متفق عليه مابيتحسبش متأخر قبل الموعد ده */
    private function bucketSql(string $side): string
    {
        $due = $side === 'refund' ? 'DATE(due_date)' : 'DATE(COALESCE(promised_at, due_date))';
        $sql = "CASE WHEN {$due} >= '" . now()->toDateString() . "' THEN 'upcoming'";
        foreach (array_filter(self::AGING) as $key => $days) {
            $sql .= " WHEN {$due} >= '" . now()->subDays($days)->toDateString() . "' THEN '{$key}'";
        }
        return $sql . " ELSE 'older' END";
    }

    private function openTotals(array $f): array
    {
        $rows = $this->open($this->schedule($f), $f['side'])->toBase()
            ->selectRaw($this->bucketSql($f['side']) . ' AS age_bucket, COUNT(*) AS c, SUM(amount) AS a, SUM(paid_amount) AS p')
            ->groupBy('age_bucket')->get()->keyBy('age_bucket');
        $aging = [];
        foreach (array_keys(self::AGING) as $key) {
            $aging[$key] = $this->pack($rows[$key] ?? null);
        }
        return ['upcoming' => $this->pack($rows['upcoming'] ?? null), 'overdue' => $this->sum(array_values($aging)), 'aging' => $aging];
    }

    private function scheduleFor(array $f, string $status, ?string $aging): Builder
    {
        $query = $this->schedule($f);
        if ($status === 'all') {
            return $query->where(fn ($q) => $q->where(fn ($s) => $this->settled($s))->orWhere(fn ($o) => $this->open($o, $f['side'])));
        }
        $bucket = $this->bucketSql($f['side']);
        $query = $this->open($query, $f['side']);
        return match (true) {
            $status === 'upcoming' => $query->whereRaw("{$bucket} = 'upcoming'"),
            $aging !== null => $query->whereRaw("{$bucket} = ?", [$aging]),
            default => $query->whereRaw("{$bucket} <> 'upcoming'"),
        };
    }

    // ---------- السندات الفعلية (بتاريخ التحصيل أو الصرف) ----------

    private function voucherDate(array $f): string
    {
        return $f['side'] === 'refund' ? 'refunded_at' : 'paid_at';
    }

    private function vouchers(array $f): Builder
    {
        $refund = $f['side'] === 'refund';
        $search = trim((string) ($f['search'] ?? ''));
        $query = ($refund ? AgriContractRefund::query() : AgriInstallmentPayment::query())
            ->whereIn('agri_contract_id', $this->contracts(['search' => null] + $f)->select('id'))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('agri_contract_id', $this->contracts($f)->select('id'))
                ->orWhere('receipt_number', 'like', "%{$search}%")))
            ->when(!$refund && !empty($f['type']), fn ($q) => $q->whereIn('agri_installment_id', AgriInstallment::query()->where('type', $f['type'])->select('id')));

        return $this->between($query, $this->voucherDate($f), $f);
    }

    /** إجمالي السندات مقسوم على طريقة الدفع. السند القديم من غير طريقة بيتحسب كاش */
    private function voucherTotals(array $f): array
    {
        // التجميع على العمود الأصلي نفسه: اسم مستعار زي method بيتلخبط مع عمود بنفس الاسم في الجدول
        $methods = [];
        $rows = $this->vouchers($f)->toBase()
            ->selectRaw('payment_method, COUNT(*) AS c, SUM(amount) AS a, SUM(amount) AS p')
            ->groupBy('payment_method')->get();
        foreach ($rows as $row) {
            $key = $row->payment_method ?: 'cash';
            $methods[$key] = $this->sum([$methods[$key] ?? self::ZERO, $this->pack($row)]);
        }
        uasort($methods, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        return $methods;
    }

    // ---------- مشترك ----------

    /** مقارنة مباشرة على العمود علشان الفهرس يشتغل، واليوم الأخير داخل كامل */
    private function between(Builder $query, string $column, array $f): Builder
    {
        return $query
            ->when($f['from'] ?? null, fn ($q, $from) => $q->where($column, '>=', $from))
            ->when($f['to'] ?? null, fn ($q, $to) => $q->where($column, '<', Carbon::parse($to)->addDay()->toDateString()));
    }

    private function contracts(array $f): Builder
    {
        return AgriContract::query()
            ->when($f['location_id'] ?? null, fn ($q, $id) => $q->whereHas('plots', fn ($p) => $p->where('agri_location_id', $id)))
            ->when(trim((string) ($f['search'] ?? '')) ?: null, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('contract_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where(fn ($n) => $n->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")))));
    }

    private function totals(Builder $query): array
    {
        return $this->pack($query->toBase()->selectRaw('COUNT(*) AS c, SUM(amount) AS a, SUM(paid_amount) AS p')->first());
    }

    private function pack(?object $row): array
    {
        $amount = round((float) ($row->a ?? 0), 2);
        $paid = round((float) ($row->p ?? 0), 2);
        return ['count' => (int) ($row->c ?? 0), 'amount' => $amount, 'paid' => $paid, 'remaining' => round($amount - $paid, 2)];
    }

    private function sum(array $totals): array
    {
        $out = self::ZERO;
        foreach ($totals as $t) {
            foreach ($out as $key => $value) {
                $out[$key] = $key === 'count' ? $value + $t[$key] : round($value + $t[$key], 2);
            }
        }
        return $out;
    }

    // ---------- الصفوف ----------

    private function scheduleRows($items, string $side): array
    {
        $info = $this->info($items->pluck('agri_contract_id'), $side);
        // سندات كل قسط، علشان التفاصيل تفتح من غير تحميل تاني
        $key = $side === 'refund' ? 'agri_refund_installment_id' : 'agri_installment_id';
        $vouchers = ($side === 'refund' ? AgriContractRefund::with(['treasury', 'createdByActor']) : AgriInstallmentPayment::with('createdByActor'))
            ->whereIn($key, $items->pluck('id'))->orderBy('id')->get()->groupBy($key);
        $today = now()->startOfDay();

        return $items->map(function ($i) use ($info, $vouchers, $side, $today) {
            $remaining = round((float) $i->amount - (float) $i->paid_amount, 2);
            $promised = $side === 'collect' ? $i->promised_at : null;
            $days = (int) round($today->diffInDays(Carbon::parse($promised ?: $i->due_date)->startOfDay(), false));

            return $this->base($i->agri_contract_id, $i, $info, $side) + [
                'id' => $i->id,
                'installment_id' => $i->id,
                'paid_at' => $i->paid_at ? Carbon::parse($i->paid_at)->toDateString() : null,
                'amount' => (float) $i->amount,
                'paid_amount' => (float) $i->paid_amount,
                'remaining' => $remaining,
                'status' => $remaining <= 0.005 ? 'paid' : ($days < 0 ? 'overdue' : 'upcoming'),
                // سالب = متأخر، صفر = النهارده، موجب = باقي له
                'days' => $days,
                'vouchers' => ($vouchers[$i->id] ?? collect())->map(fn ($v) => $this->voucher($v, $info, $side))->values()->all(),
            ];
        })->values()->all();
    }

    private function voucherRows($items, string $side): array
    {
        $info = $this->info($items->pluck('agri_contract_id'), $side);
        $items->load($side === 'refund' ? ['treasury', 'createdByActor'] : ['createdByActor']);
        $key = $side === 'refund' ? 'agri_refund_installment_id' : 'agri_installment_id';

        return $items->map(function ($v) use ($info, $side, $key) {
            $installment = $info['installments'][$v->{$key}] ?? null;
            $voucher = $this->voucher($v, $info, $side);

            return $this->base($v->agri_contract_id, $installment, $info, $side) + [
                'id' => $v->id,
                'installment_id' => $installment?->id,
                'paid_at' => $voucher['date'],
                'amount' => (float) ($installment?->amount ?? $v->amount),
                'paid_amount' => (float) $v->amount,
                'remaining' => $installment ? max(0, round((float) $installment->amount - (float) $installment->paid_amount, 2)) : 0,
                'status' => 'paid',
                'days' => 0,
                'vouchers' => [$voucher],
            ];
        })->values()->all();
    }

    /** بيانات العقود والخطط لكل صفوف الصفحة مرة واحدة */
    private function info($contractIds, string $side): array
    {
        $ids = $contractIds->unique()->values();
        $refund = $side === 'refund';
        $contracts = AgriContract::with(['customer', 'salesRepresentative', 'treasury', ...($refund ? ['landReturns.location'] : ['plots.location'])])
            ->whereIn('id', $ids)->get()->keyBy('id');
        $installments = ($refund ? AgriRefundInstallment::query() : AgriInstallment::query())
            ->whereIn('agri_contract_id', $ids)->orderBy('sequence')->get()->keyBy('id');
        // رقم القسط جوه خطته، مش الترقيم الداخلي
        $plans = $installments->where('status', '!=', 'cancelled')
            ->groupBy(fn ($i) => $this->planKey($i, $side))->map(fn ($group) => $group->pluck('id')->flip());

        return compact('contracts', 'installments', 'plans');
    }

    private function planKey($i, string $side): string
    {
        return $i->agri_contract_id . '|' . ($side === 'refund' ? $i->plan_no : ($i->type ?? 'crops'));
    }

    private function base(int|string $contractId, $installment, array $info, string $side): array
    {
        $contract = $info['contracts'][$contractId] ?? null;
        $plan = $installment ? ($info['plans'][$this->planKey($installment, $side)] ?? null) : null;
        $position = $plan[$installment?->id] ?? null;
        $promised = $side === 'collect' ? $installment?->promised_at : null;
        $land = fn ($rows) => $rows->map(fn ($p) => trim(($p->location?->name ?? '') . ' قطعة ' . $p->plot_number))->implode('، ');

        if ($side === 'refund') {
            $returns = ($installment ? $contract?->landReturns->where('plan_no', $installment->plan_no)->where('status', '!=', 'cancelled')->sortBy('id') : null) ?? collect();
            $extra = [
                // all = الأرض كلها، plots = قطع منها، money = فلوس من غير أرض
                'type' => $returns->isEmpty() ? 'money' : ($returns->contains('closes_contract', true) ? 'all' : 'plots'),
                'land' => $land($returns),
                'reason' => $returns->first()?->reason ?? $contract?->refund_reason,
            ];
        } else {
            $extra = ['type' => $installment?->type ?? 'crops', 'land' => $land($contract?->plots ?? collect()), 'reason' => null];
        }

        return $extra + [
            'contract_id' => (int) $contractId,
            'contract_number' => $contract?->contract_number,
            'customer_name' => $contract?->customer?->name,
            'phone' => $contract?->customer?->phone,
            'representative' => $contract?->salesRepresentative?->name,
            'number' => $position === null ? null : $position + 1,
            'of' => $position === null ? null : $plan->count(),
            'due_date' => $installment?->due_date ? Carbon::parse($installment->due_date)->toDateString() : null,
            'promised_at' => $promised ? Carbon::parse($promised)->toDateString() : null,
        ];
    }

    private function voucher($v, array $info, string $side): array
    {
        $at = $side === 'refund' ? $v->refunded_at : $v->paid_at;
        return [
            'id' => $v->id,
            'date' => $at ? Carbon::parse($at)->toDateString() : null,
            'time' => $at ? Carbon::parse($at)->format('H:i') : null,
            'amount' => (float) $v->amount,
            'method' => $v->payment_method ?: 'cash',
            'receipt_number' => $v->receipt_number,
            'reference' => $v->reference,
            'bank_name' => $v->bank_name,
            'cheque_number' => $v->cheque_number,
            'cheque_date' => $v->cheque_date ? Carbon::parse($v->cheque_date)->toDateString() : null,
            'treasury' => $side === 'refund' ? $v->treasury?->name : ($info['contracts'][$v->agri_contract_id] ?? null)?->treasury?->name,
            'cashier' => $v->createdByActor?->name,
            'notes' => $v->notes,
        ];
    }
}