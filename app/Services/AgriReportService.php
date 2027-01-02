<?php

namespace App\Services;

use App\Models\AgriContract;
use App\Models\AgriContractCrop;
use App\Models\AgriContractPlot;
use App\Models\AgriContractRefund;
use App\Models\AgriInstallment;
use App\Models\AgriInstallmentPayment;
use App\Models\AgriRefundInstallment;
use App\Models\Customer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** كل أرقام الاستثمار الزراعي بتتحسب هنا على السيرفر، بدون تحميل العقود للمتصفح */
class AgriReportService
{
    private const LIST_LIMIT = 2000;
    private const AGENDA_LIMIT = 50;
    private const DUE = 'COALESCE(DATE(agri_installments.promised_at), agri_installments.due_date)';

    // ---------- الشاشة الرئيسية ----------
    public function summary(): array
    {
        $today = now()->toDateString();
        $month = now()->addDays(30)->toDateString();
        $refunds = fn () => AgriRefundInstallment::query()->whereIn('status', AgriRefundInstallment::OPEN)
            ->whereHas('contract', fn ($q) => $q->where('status', 'active'));

        return [
            'active_contracts' => AgriContract::query()->collectible()->count(),
            'refunding_contracts' => AgriContract::query()->where('status', 'active')
                ->whereHas('refundInstallments', fn ($q) => $q->whereIn('status', AgriRefundInstallment::OPEN))->count(),
            'outstanding' => $this->totals($this->openInstallments()),
            'overdue' => $this->agenda($this->openInstallments()->whereRaw(self::DUE . ' < ?', [$today])),
            'soon' => $this->agenda($this->openInstallments()->whereRaw(self::DUE . ' BETWEEN ? AND ?', [$today, $month])),
            'refunds_due' => $this->totals($refunds()) + [
                'items' => $refunds()->with('contract.customer')->orderBy('due_date')->limit(self::AGENDA_LIMIT)->get()
                    ->map(fn (AgriRefundInstallment $r) => $this->agendaRow($r, $r->due_date))->values(),
            ],
        ];
    }

    private function openInstallments(?\Closure $contractFilter = null): Builder
    {
        return AgriInstallment::query()
            ->whereNotIn('agri_installments.status', ['paid', 'cancelled'])
            ->whereRaw('agri_installments.amount - agri_installments.paid_amount > 0.005')
            ->whereHas('contract', function ($q) use ($contractFilter) {
                $q->collectible();
                if ($contractFilter) $contractFilter($q);
            });
    }

    private function totals(Builder $query): array
    {
        $row = $query->toBase()->selectRaw('COUNT(*) AS c, COALESCE(SUM(amount - paid_amount), 0) AS total')->first();
        return ['count' => (int) $row->c, 'amount' => round((float) $row->total, 2)];
    }

    private function agenda(Builder $query): array
    {
        return $this->totals(clone $query) + [
            'items' => $query->with('contract.customer')->orderByRaw(self::DUE)->limit(self::AGENDA_LIMIT)->get()
                ->map(fn (AgriInstallment $i) => $this->agendaRow($i, $i->promised_at ?? $i->due_date))->values(),
        ];
    }

    private function agendaRow(AgriInstallment|AgriRefundInstallment $row, $due): array
    {
        return [
            'id' => $row->id,
            'contract_id' => $row->agri_contract_id,
            'contract_number' => $row->contract?->contract_number,
            'customer_name' => $row->contract?->customer?->name,
            'due_date' => $due?->toDateString(),
            'remaining' => $row->remaining(),
        ];
    }

    // ---------- العملاء شهر بشهر ----------
    /**
     * صف لكل عميل: مطلوب منه كام في الشهر، دفع إيه، وفاضل إيه.
     * كله بتاريخ الاستحقاق الفعلي (لو القسط متأجل يبقى بموعد التأجيل).
     */
    public function customers(string $month): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $from = $start->toDateString();
        $to = $start->copy()->endOfMonth()->toDateString();
        $today = now()->toDateString();
        $due = self::DUE;
        $left = '(agri_installments.amount - agri_installments.paid_amount)';
        $sum = fn (string $when, string $what) => "COALESCE(SUM(CASE WHEN {$when} THEN {$what} ELSE 0 END), 0)";

        $contracts = AgriContract::query()
            ->with(['plots:id,agri_contract_id,agri_location_id', 'refundInstallments' => fn ($q) => $q->whereIn('status', AgriRefundInstallment::OPEN)])
            ->withSum('refunds', 'amount')->withSum('installmentPayments', 'amount')
            ->orderByDesc('id')->get();

        $dues = AgriInstallment::query()->toBase()
            ->whereIn('agri_contract_id', $contracts->where('status', 'active')->where('refund_closes_contract', false)->pluck('id'))
            ->where('status', '!=', 'cancelled')
            ->groupBy('agri_contract_id')
            ->selectRaw("agri_contract_id,
                {$sum("{$due} BETWEEN ? AND ?", '1')} AS month_count,
                {$sum("{$due} BETWEEN ? AND ?", 'amount')} AS month_amount,
                {$sum("{$due} BETWEEN ? AND ?", 'paid_amount')} AS month_paid,
                {$sum("{$due} BETWEEN ? AND ? AND {$due} < ?", $left)} AS month_missed,
                {$sum("{$due} < ? AND {$due} < ?", $left)} AS overdue_before,
                {$sum("{$due} < ?", $left)} AS overdue,
                SUM(CASE WHEN {$due} < ? AND {$left} > 0.005 THEN 1 ELSE 0 END) AS overdue_count,
                MIN(CASE WHEN {$due} >= ? AND {$left} > 0.005 THEN {$due} END) AS next_due,
                MIN(CASE WHEN {$left} > 0.005 THEN {$due} END) AS oldest_due,
                MAX({$due}) AS last_due",
                [$from, $to, $from, $to, $from, $to, $from, $to, $today, $from, $today, $today, $today, $today])
            ->get()->keyBy('agri_contract_id');

        $collected = AgriInstallmentPayment::query()->toBase()->whereIn('agri_contract_id', $contracts->pluck('id'))
            ->whereBetween('paid_at', [$start, $start->copy()->endOfMonth()])
            ->groupBy('agri_contract_id')->selectRaw('agri_contract_id, SUM(amount) AS total')->pluck('total', 'agri_contract_id');

        $byCustomer = $contracts->groupBy('customer_id');
        $rows = Customer::query()->orderBy('name')
            ->get(['id', 'customer_code', 'name', 'phone', 'email', 'address', 'notes', 'active', 'branch_id', 'created_at'])
            ->map(fn (Customer $c) => $this->customerRow($c, $byCustomer->get($c->id) ?? collect(), $dues, $collected, $month, $from, $to));

        return ['month' => $month, 'today' => $today, 'customers' => $rows->values()];
    }

    private function customerRow(Customer $customer, Collection $contracts, Collection $dues, Collection $collected, string $month, string $from, string $to): array
    {
        $mine = $contracts->map(fn ($c) => $dues->get($c->id))->filter();
        $total = fn (string $field) => round((float) $mine->sum($field), 2);
        $active = $contracts->where('status', 'active');
        $refunds = $active->flatMap->refundInstallments;
        $net = fn ($c) => (float) $c->paid_amount - (float) $c->refunds_sum_amount;
        $remaining = fn ($c) => $c->status !== 'active' || $c->refund_closes_contract ? 0.0 : max(0, round((float) $c->grand_total - $net($c)
            + ($c->land_return_info ? $c->refundInstallments->sum(fn ($r) => $r->remaining()) : 0), 2));
        // المقدم متسجل على العقد نفسه، فبيتحسب في شهر عمل العقد
        $downs = $contracts->filter(fn ($c) => $c->created_at?->format('Y-m') === $month)
            ->sum(fn ($c) => (float) $c->paid_amount - (float) $c->installment_payments_sum_amount);

        return [
            'id' => $customer->id,
            'customer_code' => $customer->customer_code,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'address' => $customer->address,
            'notes' => $customer->notes,
            'active' => $customer->active,
            'created_at' => $customer->created_at?->toDateString(),
            'contracts' => $contracts->map(fn ($c) => [
                'id' => $c->id,
                'contract_number' => $c->contract_number,
                'state' => $c->status !== 'active' ? 'cancelled' : ($c->refundInstallments->isNotEmpty() ? 'refunding' : 'active'),
                'grand_total' => (float) $c->grand_total,
                'paid' => round($net($c), 2),
                'remaining' => $remaining($c),
                'overdue' => round((float) ($dues->get($c->id)?->overdue ?? 0), 2),
                'next_due' => $dues->get($c->id)?->next_due,
                'last_due' => $dues->get($c->id)?->last_due,
            ])->values(),
            'location_ids' => $contracts->flatMap->plots->pluck('agri_location_id')->unique()->values(),
            'representative_ids' => $contracts->pluck('sales_representative_id')->filter()->unique()->values(),
            'total' => round((float) $active->sum('grand_total'), 2),
            'paid' => round($active->sum($net), 2),
            'remaining' => round($active->sum($remaining), 2),
            'month_count' => (int) $mine->sum('month_count'),
            'month_amount' => $total('month_amount'),
            'month_paid' => $total('month_paid'),
            'month_remaining' => round($total('month_amount') - $total('month_paid'), 2),
            'month_missed' => $total('month_missed'),
            'month_collected' => round((float) $contracts->sum(fn ($c) => $collected->get($c->id, 0)) + $downs, 2),
            'overdue_before' => $total('overdue_before'),
            'overdue' => $total('overdue'),
            'overdue_count' => (int) $mine->sum('overdue_count'),
            'oldest_due' => $mine->pluck('oldest_due')->filter()->min(),
            'next_due' => $mine->pluck('next_due')->filter()->min(),
            'ends_this_month' => $mine->contains(fn ($d) => $d->last_due >= $from && $d->last_due <= $to),
            'refund_due' => round($refunds->sum(fn ($r) => $r->remaining()), 2),
        ];
    }

    // ---------- التقارير ----------
    /** @param array{from: string, to: string, location_id?: ?int, customer_id?: ?int, sales_representative_id?: ?int} $filters */
    public function report(array $filters): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $period = [$from, $to];
        $filter = fn ($q) => $q
            ->when($filters['customer_id'] ?? null, fn ($w, $id) => $w->where('customer_id', $id))
            ->when($filters['sales_representative_id'] ?? null, fn ($w, $id) => $w->where('sales_representative_id', $id))
            ->when($filters['location_id'] ?? null, fn ($w, $id) => $w->whereHas('plots', fn ($p) => $p->where('agri_location_id', $id)));

        $contracts = AgriContract::query()->where($filter)->where('status', 'active')
            ->whereBetween('start_date', [$from->toDateString(), $to->toDateString()])
            ->with(['customer:id,name', 'salesRepresentative:id,name'])
            ->withSum('refunds', 'amount')
            ->orderByDesc('id')->get();

        $collections = $this->collections($filter, $period);
        $refunds = AgriContractRefund::query()->whereBetween('refunded_at', $period)->whereHas('contract', $filter)
            ->with('contract.customer', 'treasury', 'createdByActor')->orderByDesc('refunded_at')->get()
            ->map(fn (AgriContractRefund $r) => [
                'id' => "refund-{$r->id}",
                'date' => $r->refunded_at->toDateString(),
                'contract_id' => $r->agri_contract_id,
                'contract_number' => $r->contract?->contract_number,
                'customer_name' => $r->contract?->customer?->name,
                'method' => $r->payment_method,
                'receipt_number' => $r->receipt_number,
                'treasury_name' => $r->treasury?->name,
                'created_by_name' => $r->createdByActor?->name,
                'amount' => (float) $r->amount,
            ]);

        $collected = round($collections->sum('amount'), 2);
        $refunded = round($refunds->sum('amount'), 2);
        $today = now()->toDateString();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'totals' => [
                'contracts' => $contracts->count(),
                'contract_value' => round((float) $contracts->sum('grand_total'), 2),
                'crops_value' => round((float) $contracts->sum('crops_total'), 2),
                'services_value' => round((float) $contracts->sum('services_total'), 2),
                'collected' => $collected,
                'refunded' => $refunded,
                'net' => round($collected - $refunded, 2),
                'outstanding' => $this->totals($this->openInstallments($filter)),
                'overdue' => $this->totals($this->openInstallments($filter)->whereRaw(self::DUE . ' < ?', [$today])),
                'refunds_due' => $this->totals(AgriRefundInstallment::query()->whereIn('status', AgriRefundInstallment::OPEN)
                    ->whereHas('contract', fn ($q) => $q->where('status', 'active')->where($filter))),
            ],
            'monthly' => $this->monthly($from, $to, $contracts, $collections, $refunds),
            'aging' => $this->aging($filter),
            'by_method' => $collections->groupBy('method')
                ->map(fn (Collection $rows, $method) => ['method' => $method, 'count' => $rows->count(), 'amount' => round($rows->sum('amount'), 2)])
                ->sortByDesc('amount')->values(),
            'collections' => $collections->take(self::LIST_LIMIT)->values(),
            'refunds' => $refunds->take(self::LIST_LIMIT)->values(),
            'truncated' => max($collections->count(), $refunds->count()) > self::LIST_LIMIT,
            'receivables' => $this->receivables($filter),
            'crops' => $this->crops($contracts->pluck('id')),
            'representatives' => $contracts->groupBy('sales_representative_id')->map(fn (Collection $rows) => [
                'name' => $rows->first()->salesRepresentative?->name ?? 'بدون مندوب',
                'contracts' => $rows->count(),
                'value' => round((float) $rows->sum('grand_total'), 2),
                'collected' => round($rows->sum(fn ($c) => (float) $c->paid_amount - (float) $c->refunds_sum_amount), 2),
            ])->sortByDesc('value')->values(),
        ];
    }

    /** التحصيلات = مدفوعات الأقساط + المقدمات (المقدم متسجل على العقد نفسه) */
    private function collections(\Closure $filter, array $period): Collection
    {
        $payments = AgriInstallmentPayment::query()->whereBetween('paid_at', $period)->whereHas('contract', $filter)
            ->with('contract.customer', 'contract.treasury', 'installment:id,type,sequence', 'createdByActor')->get()
            ->map(fn (AgriInstallmentPayment $p) => $this->collectionRow($p->contract, [
                'id' => "payment-{$p->id}",
                'date' => $p->paid_at->toDateString(),
                'kind' => $p->installment?->type === 'services' ? 'services' : 'crops',
                'method' => $p->payment_method,
                'receipt_number' => $p->receipt_number,
                'created_by_name' => $p->createdByActor?->name,
                'amount' => (float) $p->amount,
            ]));

        $downs = AgriContract::query()->where($filter)->whereBetween('created_at', $period)->where('paid_amount', '>', 0)
            ->with('customer', 'treasury', 'createdByActor')->withSum('installmentPayments', 'amount')->get()
            ->flatMap(function (AgriContract $c) {
                $services = (float) $c->services_down_amount;
                $crops = round((float) $c->paid_amount - (float) $c->installment_payments_sum_amount - $services, 2);
                return collect([
                    ['down_crops', $crops, $c->down_payment_info],
                    ['down_services', $services, $c->services_payment_info],
                ])->filter(fn ($d) => $d[1] > 0.005)->map(fn ($d) => $this->collectionRow($c, [
                    'id' => "{$d[0]}-{$c->id}",
                    'date' => $c->created_at->toDateString(),
                    'kind' => $d[0],
                    'method' => $d[2]['method'] ?? 'cash',
                    'receipt_number' => $d[2]['receipt_number'] ?? null,
                    'created_by_name' => $c->createdByActor?->name,
                    'amount' => $d[1],
                ]));
            });

        return $payments->concat($downs)->sortByDesc('date')->values();
    }

    private function collectionRow(?AgriContract $contract, array $row): array
    {
        return $row + [
            'contract_id' => $contract?->id,
            'contract_number' => $contract?->contract_number,
            'customer_name' => $contract?->customer?->name,
            'treasury_name' => $contract?->treasury?->name,
        ];
    }

    private function monthly(Carbon $from, Carbon $to, Collection $contracts, Collection $collections, Collection $refunds): array
    {
        $sum = fn (Collection $rows, callable $month, string $field) => $rows->groupBy($month)->map(fn ($g) => round((float) $g->sum($field), 2));
        $value = $sum($contracts, fn ($c) => $c->start_date->format('Y-m'), 'grand_total');
        $in = $sum($collections, fn ($c) => substr($c['date'], 0, 7), 'amount');
        $out = $sum($refunds, fn ($r) => substr($r['date'], 0, 7), 'amount');

        $months = [];
        // Stepping from the first of the month keeps 31-day starts from skipping February.
        for ($m = $from->copy()->startOfMonth(); $m <= $to; $m->addMonth()) {
            $key = $m->format('Y-m');
            $months[] = ['month' => $key, 'contracts' => $value[$key] ?? 0, 'collected' => $in[$key] ?? 0, 'refunded' => $out[$key] ?? 0];
        }
        return $months;
    }

    private function aging(\Closure $filter): array
    {
        $day = fn (int $ago) => now()->subDays($ago)->toDateString();
        $between = fn (string $from, string $to) => $this->totals($this->openInstallments($filter)->whereRaw(self::DUE . ' BETWEEN ? AND ?', [$from, $to]));

        return [
            ['key' => 'not_due'] + $this->totals($this->openInstallments($filter)->whereRaw(self::DUE . ' >= ?', [$day(0)])),
            ['key' => '1_30'] + $between($day(30), $day(1)),
            ['key' => '31_60'] + $between($day(60), $day(31)),
            ['key' => '61_90'] + $between($day(90), $day(61)),
            ['key' => '90_plus'] + $this->totals($this->openInstallments($filter)->whereRaw(self::DUE . ' <= ?', [$day(91)])),
        ];
    }

    private function receivables(\Closure $filter): Collection
    {
        $today = now()->toDateString();

        return AgriContract::query()->collectible()->where($filter)->with('customer:id,name,phone')
            ->withSum('refunds', 'amount')
            ->withSum(['installments as overdue_amount' => fn ($q) => $q->whereNotIn('status', ['paid', 'cancelled'])
                ->whereRaw(self::DUE . ' < ?', [$today])], 'amount')
            ->withSum(['installments as overdue_paid' => fn ($q) => $q->whereNotIn('status', ['paid', 'cancelled'])
                ->whereRaw(self::DUE . ' < ?', [$today])], 'paid_amount')
            ->get()->groupBy('customer_id')->map(function (Collection $rows) {
                $paid = $rows->sum(fn ($c) => (float) $c->paid_amount - (float) $c->refunds_sum_amount);
                $total = (float) $rows->sum('grand_total');
                return [
                    'customer_name' => $rows->first()->customer?->name,
                    'phone' => $rows->first()->customer?->phone,
                    'contracts' => $rows->count(),
                    'total' => round($total, 2),
                    'paid' => round($paid, 2),
                    'remaining' => round($total - $paid, 2),
                    'overdue' => round((float) $rows->sum('overdue_amount') - (float) $rows->sum('overdue_paid'), 2),
                ];
            })->sortByDesc('remaining')->values();
    }

    private function crops(Collection $contractIds): Collection
    {
        return AgriContractCrop::query()->whereIn('agri_contract_id', $contractIds)
            // المحاصيل اللي رجعت مع أرضها مش محسوبة
            ->where('feddan', '>', 0)
            ->whereNotIn('agri_contract_plot_id', AgriContractPlot::query()->whereNotNull('returned_at')->select('id'))
            ->with('product')->get()
            ->groupBy('product_id')->map(fn (Collection $rows) => [
                'name' => $rows->first()->product?->name ?? '—',
                'feddan' => round((float) $rows->sum('feddan'), 3),
                'value' => round((float) $rows->sum('total_price'), 2),
            ])->sortByDesc('value')->values();
    }
}
