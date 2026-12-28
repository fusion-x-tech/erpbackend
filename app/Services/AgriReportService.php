<?php

namespace App\Services;

use App\Models\AgriContract;
use App\Models\AgriContractCrop;
use App\Models\AgriContractRefund;
use App\Models\AgriInstallment;
use App\Models\AgriInstallmentPayment;
use App\Models\AgriRefundInstallment;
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
        return AgriContractCrop::query()->whereIn('agri_contract_id', $contractIds)->with('product')->get()
            ->groupBy('product_id')->map(fn (Collection $rows) => [
                'name' => $rows->first()->product?->name ?? '—',
                'feddan' => round((float) $rows->sum('feddan'), 3),
                'value' => round((float) $rows->sum('total_price'), 2),
            ])->sortByDesc('value')->values();
    }
}
