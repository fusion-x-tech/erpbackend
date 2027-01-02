<?php

namespace App\Http\Controllers;

use App\Models\AgriContract;
use App\Models\AgriLocation;
use App\Models\AgriService;
use App\Models\AgriRefundInstallment;
use App\Services\AgriInvestmentService;
use App\Services\AgriReportService;
use App\Support\AgriPayment;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgriInvestmentController extends Controller
{
    private const RELATIONS = AgriInvestmentService::RELATIONS;

    private const BUSINESS_TYPES = [
        'general' => 'عام', 'retail' => 'تجزئة ومبيعات', 'manufacturing' => 'مصنع وتصنيع', 'services' => 'خدمات',
        'automotive' => 'خدمات سيارات', 'contracting' => 'مقاولات ومشروعات', 'agri_investment' => 'استثمار زراعي',
    ];

    public function __construct(private AgriInvestmentService $service, private AgriReportService $reports)
    {
    }

    // ---------- Dashboard & reports ----------
    public function summary()
    {
        return response()->json(['data' => $this->reports->summary()]);
    }

    public function reports(Request $request)
    {
        $filters = $request->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
            'location_id' => 'nullable|integer',
            'customer_id' => 'nullable|integer',
            'sales_representative_id' => 'nullable|integer',
        ]);
        return response()->json(['data' => $this->reports->report($filters)]);
    }

    /** العملاء ومطلوب من كل واحد إيه في شهر معين */
    public function customers(Request $request)
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m']);
        return response()->json(['data' => $this->reports->customers($data['month'])]);
    }

    // ---------- Settings ----------
    private function currentBusinessType(): string
    {
        $user = auth()->user();
        if ($user?->tenant_id) {
            $tenant = \App\Models\Tenant::withoutGlobalScopes()->find($user->tenant_id);
            if ($tenant?->business_type) {
                return (string) $tenant->business_type;
            }
        }
        return (string) ($user?->business_type ?: 'general');
    }

    public function settings()
    {
        return response()->json([
            'business_type' => $this->currentBusinessType(),
            'business_types' => collect(self::BUSINESS_TYPES)
                ->map(fn ($label, $value) => compact('value', 'label'))->values(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        // Business type is managed by the Super Admin; read-only here.
        $request->validate(['business_type' => ['nullable', Rule::in(array_keys(self::BUSINESS_TYPES))]]);
        return $this->settings();
    }

    // ---------- Locations ----------
    public function locations(Request $request)
    {
        $locations = AgriLocation::query()
            ->when($request->filled('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->with(['branch', 'storedReturns.contract.customer', 'activePlots.contract' => fn ($q) => $q->withoutGlobalScope('branch')->with('customer')])
            ->orderBy('id')->get()
            ->map(fn (AgriLocation $l) => $this->locationArray($l));

        return response()->json(['data' => $locations]);
    }

    private function locationRules(string $required): array
    {
        return [
            'name' => "$required|string|max:255",
            'branch_id' => 'nullable|exists:branches,id',
            'total_feddan' => "$required|numeric|min:0",
            'notes' => 'nullable|string',
            'active' => 'nullable|boolean',
        ];
    }

    public function storeLocation(Request $request)
    {
        $data = $request->validate($this->locationRules('required'));
        $location = AgriLocation::create($data + ['active' => true]);
        return response()->json(['data' => $this->locationArray($location->fresh())], 201);
    }

    public function updateLocation(Request $request, AgriLocation $location)
    {
        $data = $request->validate($this->locationRules('sometimes'));
        $used = $location->usedFeddan();
        if (isset($data['total_feddan']) && (float) $data['total_feddan'] < $used) {
            return response()->json(['message' => "الإجمالي لا يمكن أن يكون أقل من المحجوز حالياً ({$used})"], 422);
        }
        $location->update($data);
        return response()->json(['data' => $this->locationArray($location->fresh())]);
    }

    public function destroyLocation(AgriLocation $location)
    {
        if ($location->activePlots()->exists()) {
            return response()->json(['message' => 'لا يمكن حذف مكان فيه حجوزات نشطة'], 422);
        }
        $location->delete();
        return response()->json(['message' => 'تم حذف المكان']);
    }

    private function locationArray(AgriLocation $l): array
    {
        $l->loadMissing(['branch', 'storedReturns.contract.customer', 'activePlots.contract' => fn ($q) => $q->withoutGlobalScope('branch')->with('customer')]);
        $used = (float) $l->activePlots->sum('feddan');
        return [
            'id' => $l->id,
            'name' => $l->name,
            'branch_id' => $l->branch_id,
            'branch' => $l->branch?->name,
            'total_feddan' => (float) $l->total_feddan,
            'used_feddan' => round($used, 3),
            'available_feddan' => round((float) $l->total_feddan - $used, 3),
            'notes' => $l->notes,
            'active' => (bool) $l->active,
            'plots' => $l->activePlots
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'plot_number' => $p->plot_number,
                    'feddan' => (float) $p->feddan,
                    'contract_id' => $p->agri_contract_id,
                    'contract_number' => $p->contract?->contract_number,
                    'customer_id' => $p->contract?->customer_id,
                    'customer_name' => $p->contract?->customer?->name,
                ])->values(),
            // مخزن الأرض: القطع اللي رجعت من العملاء ومستنية حجز جديد
            'returned_plots' => $l->storedReturns
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'plot_number' => $r->plot_number,
                    'feddan' => (float) $r->feddan,
                    'value' => (float) $r->value,
                    'refund_amount' => (float) $r->refund_amount,
                    'return_date' => $r->return_date?->toDateString(),
                    'contract_id' => $r->agri_contract_id,
                    'contract_number' => $r->contract?->contract_number,
                    'customer_name' => $r->contract?->customer?->name,
                ])->values(),
        ];
    }

    // ---------- Services ----------
    public function services(Request $request)
    {
        $services = AgriService::query()
            ->when($request->filled('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['data' => $services]);
    }

    private function serviceRules(string $required, ?int $ignore = null): array
    {
        return [
            'name' => "$required|string|max:255",
            'name_ar' => 'nullable|string|max:255',
            'code' => ['nullable', 'string', 'max:100', Rule::unique('agri_services', 'code')->ignore($ignore)],
            'active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'notes' => 'nullable|string',
        ];
    }

    public function storeService(Request $request)
    {
        $data = $request->validate($this->serviceRules('required'));
        return response()->json(['data' => AgriService::create($data + ['active' => true])], 201);
    }

    public function updateService(Request $request, AgriService $service)
    {
        $service->update($request->validate($this->serviceRules('sometimes', $service->id)));
        return response()->json(['data' => $service->fresh()]);
    }

    public function destroyService(AgriService $service)
    {
        if ($service->contractServices()->exists()) {
            return response()->json(['message' => 'لا يمكن حذف خدمة مستخدمة في عقود'], 422);
        }
        $service->delete();
        return response()->json(['message' => 'تم حذف الخدمة']);
    }

    // ---------- Contracts ----------
public function contracts(Request $request)
{
    // view=list: بيانات القائمة فقط، والتفاصيل تتحمل عند فتح العقد
    $list = $request->input('view') === 'list';

    $contracts = AgriContract::query()
        ->with($list
            ? [
                'customer',
                'installments',
                'refundInstallments',
                'plots',
                'landReturns',
            ]
            : self::RELATIONS
        )
        ->withSum('refunds', 'amount')
        ->when($request->status === 'refunding', fn ($q) => $q
            ->where('status', 'active')
            ->whereHas('refundInstallments', fn ($r) =>
                $r->whereIn('status', AgriRefundInstallment::OPEN)
            )
        )
        ->when(
            $request->filled('status') && $request->status !== 'refunding',
            fn ($q) => $q->where('status', $request->status)
        )
        ->when(
            $request->filled('customer_id'),
            fn ($q) => $q->where('customer_id', $request->customer_id)
        )
        ->when($request->filled('search'), fn ($q) => $q->where(function ($w) use ($request) {
            $w->where('contract_number', 'like', '%' . $request->search . '%')
                ->orWhereHas('customer', fn ($c) =>
                    $c->where('name', 'like', '%' . $request->search . '%')
                );
        }))
        ->latest('id')
        ->paginate(min((int) $request->get('per_page', 15), 100));

    return response()->json([
        'data' => collect($contracts->items())
            ->map(fn (AgriContract $c) =>
                $list ? $this->listArray($c) : $this->contractArray($c)
            )
            ->values(),

        'pagination' => [
            'current_page' => $contracts->currentPage(),
            'last_page' => $contracts->lastPage(),
            'total' => $contracts->total(),
            'per_page' => $contracts->perPage(),
        ],
    ]);
}

    public function storeContract(Request $request)
    {
        $frequency = Rule::in(array_keys(AgriInvestmentService::FREQUENCIES));
        $method = Rule::in(AgriPayment::METHODS);

        $rules = [
            'customer_id' => 'required|exists:customers,id',
            'sales_representative_id' => 'nullable|exists:sales_representatives,id',
            'branch_id' => 'nullable|exists:branches,id',
            'treasury_id' => 'required|exists:treasuries,id',
            'currency_id' => 'nullable|exists:currencies,id',
            'budget' => 'required|numeric|gt:0',
            'start_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'plots' => 'required|array|min:1',
            'plots.*.agri_location_id' => 'required|exists:agri_locations,id',
            'plots.*.plot_number' => 'required|string|max:100',
            'plots.*.feddan' => 'required|numeric|gt:0',
            'plots.*.crops' => 'required|array|min:1',
            'plots.*.crops.*.product_id' => 'required|exists:products,id',
            'plots.*.crops.*.feddan' => 'required|numeric|gt:0',
            'plots.*.crops.*.total_price' => 'nullable|numeric|min:0',
            'plots.*.crops.*.notes' => 'nullable|string',
            'services' => 'nullable|array',
            'services.*.agri_service_id' => 'required|exists:agri_services,id',
            'services.*.price' => 'required|numeric|min:0',
            'services.*.notes' => 'nullable|string',
            'payment_frequency' => ['required', $frequency],
            'services_payment_frequency' => ['nullable', $frequency],
        ];
        foreach (['', 'services_'] as $p) {
            $rules += [
                "{$p}duration_years" => 'nullable|integer|min:1|max:10',
                "{$p}first_due_date" => 'nullable|date',
                "{$p}paid_amount" => 'nullable|numeric|min:0',
                "{$p}schedule" => 'nullable|array|max:120',
                "{$p}schedule.*.due_date" => 'required|date',
                "{$p}schedule.*.amount" => 'required|numeric|gt:0',
                "{$p}down_payment" => 'nullable|array',
                "{$p}down_payment.method" => ['nullable', $method],
                "{$p}down_payment.receipt_number" => 'nullable|string|max:100',
                "{$p}down_payment.reference" => 'nullable|string|max:100',
                "{$p}down_payment.bank_name" => 'nullable|string|max:150',
                "{$p}down_payment.cheque_number" => 'nullable|string|max:100',
                "{$p}down_payment.cheque_date" => 'nullable|date',
            ];
        }

        $data = $request->validate($rules);
        $data['created_by'] = $request->user()?->id;

        return $this->respond(fn () => $this->service->create($data), 201);
    }

    public function showContract(AgriContract $contract)
    {
        return response()->json(['data' => $this->contractArray($contract->load(self::RELATIONS))]);
    }

    public function cancelContract(AgriContract $contract)
    {
        return $this->respond(fn () => $this->service->cancel($contract->id));
    }

    public function payInstallment(Request $request, AgriContract $contract)
    {
        $data = $request->validate([
            'installment_id' => 'required|exists:agri_installments,id',
            'amount' => 'required|numeric|min:0',
            'payment_method' => ['required', Rule::in(AgriPayment::METHODS)],
            'receipt_number' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:100',
            'bank_name' => 'nullable|string|max:150',
            'cheque_number' => 'nullable|string|max:100',
            'cheque_date' => 'nullable|date',
            'promised_at' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        return $this->respond(fn () => $this->service->payInstallment(
            $contract->id,
            (int) $data['installment_id'],
            (float) $data['amount'],
            ['method' => $data['payment_method']] + $data,
            $data['promised_at'] ?? null,
            $data['notes'] ?? null,
            $request->user()?->id,
        ));
    }

    public function rescheduleContract(Request $request, AgriContract $contract)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['crops', 'services'])],
            'frequency' => ['required', Rule::in(array_keys(AgriInvestmentService::FREQUENCIES))],
            'reason' => 'nullable|string|max:150',
            'schedule' => 'required|array|min:1|max:120',
            'schedule.*.due_date' => 'required|date',
            'schedule.*.amount' => 'required|numeric|gt:0',
        ]);

        return $this->respond(fn () => $this->service->reschedule($contract->id, $data));
    }

    public function refundContract(Request $request, AgriContract $contract)
    {
        $data = $request->validate(['amount' => 'required|numeric|gt:0'] + $this->refundPaymentRules());

        return $this->respond(fn () => $this->service->refund(
            $contract->id, (float) $data['amount'], $data['notes'] ?? null, $request->user()?->id,
            ['method' => $data['payment_method'] ?? 'cash'] + $data
        ));
    }

    public function storeRefundPlan(Request $request, AgriContract $contract)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0',
            'closes_contract' => 'required|boolean',
            'plots' => 'nullable|array|max:200',
            'plots.*.id' => 'required|integer|distinct',
            // المحاصيل الراجعة من كل قطعة، أو فدادين بس وتتوزع على محاصيلها بالنسبة
            'plots.*.feddan' => 'required_without:plots.*.crops|numeric|gt:0',
            'plots.*.crops' => 'nullable|array|max:100',
            'plots.*.crops.*.id' => 'required|integer',
            'plots.*.crops.*.feddan' => 'required|numeric|gt:0',
            'plots.*.refund_amount' => 'required|numeric|min:0',
            'reason' => 'nullable|string|max:500',
            'frequency' => ['nullable', Rule::in(array_keys(AgriInvestmentService::FREQUENCIES))],
            'count' => 'nullable|integer|min:1|max:120',
            'first_due_date' => 'nullable|date',
            'schedule' => 'nullable|array|max:120',
            'schedule.*.due_date' => 'required|date',
            'schedule.*.amount' => 'required|numeric|gt:0',
        ]);
        $data['created_by'] = $request->user()?->id;

        return $this->respond(fn () => $this->service->createRefundPlan($contract->id, $data), 201);
    }

    public function payRefundInstallment(Request $request, AgriContract $contract)
    {
        $data = $request->validate([
            'refund_installment_id' => 'required|integer',
            'amount' => 'required|numeric|gt:0',
        ] + $this->refundPaymentRules());

        return $this->respond(fn () => $this->service->payRefundInstallment(
            $contract->id, (int) $data['refund_installment_id'], (float) $data['amount'],
            ['method' => $data['payment_method'] ?? 'cash'] + $data, $data['notes'] ?? null, $request->user()?->id
        ));
    }

    public function cancelRefundPlan(AgriContract $contract)
    {
        return $this->respond(fn () => $this->service->cancelRefundPlan($contract->id));
    }

    private function refundPaymentRules(): array
    {
        return [
            'payment_method' => ['nullable', Rule::in(array_diff(AgriPayment::METHODS, ['deferred']))],
            'receipt_number' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:100',
            'bank_name' => 'nullable|string|max:150',
            'cheque_number' => 'nullable|string|max:100',
            'cheque_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    private function respond(callable $action, int $status = 200)
    {
        try {
            $contract = $action();
        } catch (QueryException $e) {
            // QueryException is a RuntimeException: never show SQL to the user.
            report($e);
            return response()->json(['message' => 'حصل خطأ أثناء الحفظ، حاول مرة تانية'], 500);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->contractArray($contract)], $status);
    }

private function listArray(AgriContract $c): array
{
    $net = round(
        (float) $c->paid_amount - (float) $c->refunds_sum_amount,
        2
    );

    $returns = $c->landReturns->where('status', '!=', 'cancelled');

    // جزء من قطعة رجع بيقلل مساحتها، فبنضيفه علشان الإجمالي يفضل مساحة العقد الأصلية
    $landTotal = round((float) $c->plots->sum('feddan') + (float) $returns->filter(fn ($r) => $r->crops)->sum('feddan'), 3);

    // كل اللي رجع: قطع كاملة أو محاصيل محددة منها
    $landReturned = round((float) $returns->sum('feddan'), 3);

    // منع ظهور مساحة مسترجعة أكبر من مساحة العقد
    $landReturned = min($landReturned, $landTotal);

    $landStatus = null;

    if ($landTotal > 0) {
        if ($landReturned <= 0) {
            $landStatus = 'none';
        } elseif ($landReturned >= $landTotal) {
            $landStatus = 'full';
        } else {
            $landStatus = 'partial';
        }
    }

    return [
        'id' => $c->id,
        'contract_number' => $c->contract_number,

        'customer' => $c->customer
            ? [
                'id' => $c->customer->id,
                'name' => $c->customer->name,
                'phone' => $c->customer->phone,
            ]
            : null,

        'status' => $c->status,
        'start_date' => $c->start_date?->toDateString(),

        'grand_total' => (float) $c->grand_total,
        'net_paid_amount' => $net,
        'remaining_amount' => $this->customerRemaining($c, $net),

        // بيانات مساحة الأرض
        'land_total_feddan' => $landTotal,
        'land_returned_feddan' => $landReturned,
        'land_status' => $landStatus,

        'refund_plan' => $this->refundPlanArray($c),

        'installments' => $c->installments
            ->reject(fn ($i) => $this->replaced($c, $i))
            ->values()
            ->map(fn ($i) => [
                'id' => $i->id,
                'due_date' => $i->due_date?->toDateString(),
                'promised_at' => $i->promised_at?->toDateString(),
                'amount' => (float) $i->amount,
                'paid_amount' => (float) $i->paid_amount,
                'remaining' => $i->remaining(),
                'status' => $i->status,
            ])
            ->values(),
    ];
}
    /** قسط اتلغى بسبب إعادة الجدولة */
    private function replaced(AgriContract $c, $i): bool
    {
        return $i->status === 'cancelled'
            && ($c->status === 'active' || str_starts_with((string) $i->note, AgriInvestmentService::RESCHEDULED_NOTE));
    }

    /** عقد ملغي أو بيتقفل بالاسترجاع: مفيش حاجة مطلوبة من العميل */
    private function customerRemaining(AgriContract $c, float $net): float
    {
        if ($c->status === 'cancelled' || $c->refund_closes_contract) {
            return 0;
        }
        // ارتجاع أرض شغال: اللي لسه هيتصرف للعميل محسوب من دلوقتي
        $pending = $c->land_return_info
            ? (float) $c->refundInstallments->whereIn('status', AgriRefundInstallment::OPEN)->sum(fn ($r) => $r->remaining())
            : 0;
        return max(0, round((float) $c->grand_total - $net + $pending, 2));
    }

    /** آخر خطة استرجاع على العقد. الأقساط اللي اتلغت من غير صرف مش جزء منها */
    private function refundPlanArray(AgriContract $c): ?array
    {
        $rows = $c->refundInstallments->where('status', '!=', 'cancelled')->values();
        if ($rows->isEmpty()) {
            return null;
        }
        $rows = $rows->where('plan_no', $rows->max('plan_no'))->values();
        $total = round((float) $rows->sum('amount'), 2);
        $paid = round((float) $rows->sum('paid_amount'), 2);
        return [
            'open' => $rows->contains(fn ($r) => in_array($r->status, AgriRefundInstallment::OPEN, true)),
            'closes_contract' => (bool) $c->refund_closes_contract,
            'land' => (bool) $c->land_return_info,
            'reason' => $c->refund_reason,
            'total' => $total,
            'paid' => $paid,
            'remaining' => round($total - $paid, 2),
            'installments' => $rows->map(fn ($r, $i) => [
                'id' => $r->id,
                'sequence' => $i + 1,
                'due_date' => $r->due_date?->toDateString(),
                'amount' => (float) $r->amount,
                'paid_amount' => (float) $r->paid_amount,
                'remaining' => $r->remaining(),
                'status' => $r->status,
            ])->values(),
        ];
    }

    /** محاصيل الأرض الراجعة بالاسم والفدادين والقيمة */
    private function returnedCrops(AgriContract $c, $return): array
    {
        $crops = $c->plots->firstWhere('id', $return->agri_contract_plot_id)?->crops ?? collect();
        $rows = $return->crops ?: $crops->filter(fn ($x) => (float) $x->feddan > 0)
            ->map(fn ($x) => ['id' => $x->id, 'feddan' => $x->feddan, 'total_price' => $x->total_price])->values()->all();

        return array_map(fn ($row) => [
            'product_name' => $crops->firstWhere('id', $row['id'])?->product?->name,
            'feddan' => (float) $row['feddan'],
            'value' => (float) $row['total_price'],
        ], $rows);
    }

    private function contractArray(AgriContract $c): array
    {
        $c->loadMissing(self::RELATIONS);
        $refunded = (float) $c->refunds->sum('amount');
        $collected = (float) $c->installments->sum(fn ($i) => $i->payments->sum('amount'));
        $net = round((float) $c->paid_amount - $refunded, 2);
        $date = fn ($d, $f = 'Y-m-d') => $d ? \Carbon\Carbon::parse($d)->format($f) : null;
        $returns = $c->landReturns->where('status', '!=', 'cancelled')->values();
        // قطع رجعت والعقد مكمّل من غيرها
        $returnedPlots = $returns->filter(fn ($r) => !$r->closes_contract && !$r->crops)->pluck('agri_contract_plot_id')->all();

        return [
            'id' => $c->id,
            'contract_number' => $c->contract_number,
            'customer_id' => $c->customer_id,
            'customer' => $c->customer ? ['id' => $c->customer->id, 'name' => $c->customer->name, 'phone' => $c->customer->phone] : null,
            'sales_representative' => $c->salesRepresentative ? ['id' => $c->salesRepresentative->id, 'name' => $c->salesRepresentative->name] : null,
            'branch' => $c->branch?->name,
            'treasury_id' => $c->treasury_id,
            'treasury_name' => $c->treasury?->name,
            'budget' => (float) $c->budget,
            'paid_amount' => (float) $c->paid_amount,
            'initial_payment_amount' => max(0, round((float) $c->paid_amount - $collected, 2)),
            'refunded_amount' => $refunded,
            'net_paid_amount' => $net,
            'crops_total' => (float) $c->crops_total,
            'services_total' => (float) $c->services_total,
            'grand_total' => (float) $c->grand_total,
            'returned_total' => (float) $c->returned_total,
            'remaining_amount' => $this->customerRemaining($c, $net),
            'refund_plan' => $this->refundPlanArray($c),
            'land_returns' => $returns->map(fn ($r) => [
                'id' => $r->id,
                'plan_no' => (int) $r->plan_no,
                'location_name' => $r->location?->name,
                'plot_number' => $r->plot_number,
                'feddan' => (float) $r->feddan,
                'crops' => $this->returnedCrops($c, $r),
                'value' => (float) $r->value,
                'refund_amount' => (float) $r->refund_amount,
                'discount' => (float) $r->discount,
                'status' => $r->status,
                'return_date' => $date($r->return_date),
                'reason' => $r->reason,
            ])->values(),
            'payment_frequency' => $c->payment_frequency,
            'duration_years' => (int) $c->duration_years,
            'first_due_date' => $date($c->first_due_date),
            'down_payment_info' => $c->down_payment_info,
            'services_payment_frequency' => $c->services_payment_frequency,
            'services_duration_years' => (int) $c->services_duration_years,
            'services_first_due_date' => $date($c->services_first_due_date),
            'services_down_amount' => (float) $c->services_down_amount,
            'services_payment_info' => $c->services_payment_info,
            'start_date' => $date($c->start_date),
            'status' => $c->status,
            'notes' => $c->notes,
            'created_at' => $date($c->created_at, 'Y-m-d H:i'),
            'plots' => $c->plots->map(fn ($p) => [
                'id' => $p->id,
                'agri_location_id' => $p->agri_location_id,
                'location_name' => $p->location?->name,
                'plot_number' => $p->plot_number,
                'feddan' => (float) $p->feddan,
                'returned' => in_array($p->id, $returnedPlots, false),
                // محصول رجع كله بيفضل في الجدول بصفر علشان الارتجاع يتعكس، ومالهوش ظهور هنا
                'crops' => $p->crops->filter(fn ($cr) => (float) $cr->feddan > 0)->map(fn ($cr) => [
                    'id' => $cr->id,
                    'product_id' => $cr->product_id,
                    'product_name' => $cr->product?->name,
                    'feddan' => (float) $cr->feddan,
                    'total_price' => (float) $cr->total_price,
                    'notes' => $cr->notes,
                ])->values(),
            ])->values(),
            'services' => $c->services->map(fn ($s) => [
                'id' => $s->id,
                'agri_service_id' => $s->agri_service_id,
                'service_name' => $s->service?->name_ar ?: $s->service?->name,
                'price' => (float) $s->price,
                'notes' => $s->notes,
            ])->values(),
            'refunds' => $c->refunds->map(fn ($r) => [
                'id' => $r->id,
                'amount' => (float) $r->amount,
                'refunded_at' => $date($r->refunded_at, 'Y-m-d H:i'),
                'treasury_name' => $r->treasury?->name,
                'refund_installment_id' => $r->agri_refund_installment_id,
                'payment_method' => $r->payment_method,
                'receipt_number' => $r->receipt_number,
                'reference' => $r->reference,
                'bank_name' => $r->bank_name,
                'cheque_number' => $r->cheque_number,
                'cheque_date' => $date($r->cheque_date),
                'notes' => $r->notes,
                'created_by' => $r->created_by,
                'created_by_name' => $r->createdByActor?->name,
            ])->values(),
            // القسط المستبدل بيفضل ظاهر بس لو عليه دفعات مسجلة
            'installments' => $c->installments->reject(fn ($i) => $this->replaced($c, $i) && $i->payments->isEmpty())->values()->map(fn ($i) => [
                'id' => $i->id,
                'type' => $i->type,
                'sequence' => $i->sequence,
                'due_date' => $date($i->due_date),
                'amount' => (float) $i->amount,
                'paid_amount' => (float) $i->paid_amount,
                'remaining' => round((float) $i->amount - (float) $i->paid_amount, 2),
                'status' => $i->status,
                'paid_at' => $date($i->paid_at, 'Y-m-d H:i'),
                'is_extension' => (bool) $i->is_extension,
                'promised_at' => $date($i->promised_at),
                'note' => $i->note,
                'payments' => $i->payments->map(fn ($p) => [
                    'id' => $p->id,
                    'amount' => (float) $p->amount,
                    'payment_method' => $p->payment_method,
                    'receipt_number' => $p->receipt_number,
                    'reference' => $p->reference,
                    'bank_name' => $p->bank_name,
                    'cheque_number' => $p->cheque_number,
                    'cheque_date' => $date($p->cheque_date),
                    'paid_at' => $date($p->paid_at, 'Y-m-d H:i'),
                    'notes' => $p->notes,
                    'created_by' => $p->created_by,
                    'created_by_name' => $p->createdByActor?->name,
                ])->values(),
            ])->values(),
        ];
    }
}