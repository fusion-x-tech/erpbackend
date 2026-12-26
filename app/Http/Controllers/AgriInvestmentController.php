<?php

namespace App\Http\Controllers;

use App\Models\AgriContract;
use App\Models\AgriLocation;
use App\Models\AgriService;
use App\Services\AgriInvestmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AgriInvestmentController extends Controller
{
    public function __construct(private AgriInvestmentService $service)
    {
    }

    // ---------- Settings: business type (comes from the tenant record) ----------
    private function currentBusinessType(): string
    {
        $user = auth()->user();
        if ($user && isset($user->tenant_id) && $user->tenant_id) {
            $tenant = \App\Models\Tenant::withoutGlobalScopes()->find($user->tenant_id);
            if ($tenant && $tenant->business_type) {
                return (string) $tenant->business_type;
            }
        }
        if ($user && isset($user->business_type) && $user->business_type) {
            return (string) $user->business_type;
        }
        return 'general';
    }

    public function settings()
    {
        return response()->json([
            'business_type' => $this->currentBusinessType(),
            'business_types' => [
                ['value' => 'general', 'label' => 'عام'],
                ['value' => 'retail', 'label' => 'تجزئة ومبيعات'],
                ['value' => 'manufacturing', 'label' => 'مصنع وتصنيع'],
                ['value' => 'services', 'label' => 'خدمات'],
                ['value' => 'automotive', 'label' => 'خدمات سيارات'],
                ['value' => 'contracting', 'label' => 'مقاولات ومشروعات'],
                ['value' => 'agri_investment', 'label' => 'استثمار زراعي'],
            ],
        ]);
    }

    public function updateSettings(Request $request)
    {
        // Business type is managed by the Super Admin per tenant; this
        // endpoint stays read-compatible and only reports the current value.
        $request->validate([
            'business_type' => ['nullable', Rule::in(['general', 'retail', 'manufacturing', 'services', 'automotive', 'contracting', 'agri_investment'])],
        ]);
        return $this->settings();
    }

    // ---------- Locations ----------
    public function locations(Request $request)
    {
        $locations = AgriLocation::query()
            ->when($request->filled('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderBy('id')
            ->get()
            ->map(fn (AgriLocation $l) => $this->locationArray($l));

        return response()->json(['data' => $locations]);
    }

    public function storeLocation(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'branch_id' => 'nullable|exists:branches,id',
            'total_feddan' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
            'active' => 'nullable|boolean',
        ]);
        $location = AgriLocation::create($data + ['active' => $data['active'] ?? true]);
        return response()->json(['data' => $this->locationArray($location->fresh())], 201);
    }

    public function updateLocation(Request $request, AgriLocation $location)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'branch_id' => 'nullable|exists:branches,id',
            'total_feddan' => 'sometimes|numeric|min:0',
            'notes' => 'nullable|string',
            'active' => 'nullable|boolean',
        ]);
        $used = $location->usedFeddan();
        if (isset($data['total_feddan']) && (float) $data['total_feddan'] < $used) {
            return response()->json(['message' => "الإجمالي لا يمكن أن يكون أقل من المحجوز حالياً ({$used})"], 422);
        }
        $location->update($data);
        return response()->json(['data' => $this->locationArray($location->fresh())]);
    }

    public function destroyLocation(AgriLocation $location)
    {
        if ($location->plots()->whereHas('contract', fn ($q) => $q->where('status', 'active'))->exists()) {
            return response()->json(['message' => 'لا يمكن حذف مكان فيه حجوزات نشطة'], 422);
        }
        $location->delete();
        return response()->json(['message' => 'تم حذف المكان']);
    }

    private function locationArray(AgriLocation $l): array
    {
        $used = $l->usedFeddan();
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
            'plots' => $l->plots()->whereHas('contract', fn ($q) => $q->where('status', 'active'))
                ->with(['contract.customer'])
                ->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'plot_number' => $p->plot_number,
                    'feddan' => (float) $p->feddan,
                    'contract_id' => $p->agri_contract_id,
                    'contract_number' => $p->contract?->contract_number,
                    'customer_id' => $p->contract?->customer_id,
                    'customer_name' => $p->contract?->customer?->name,
                ])->values(),
        ];
    }

    // ---------- Services (secondary services) ----------
    public function services(Request $request)
    {
        $services = AgriService::query()
            ->when($request->filled('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        return response()->json(['data' => $services]);
    }

    public function storeService(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'name_ar' => 'nullable|string|max:255',
            'code' => 'nullable|string|max:100|unique:agri_services,code',
            'active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'notes' => 'nullable|string',
        ]);
        $service = AgriService::create($data + ['active' => $data['active'] ?? true]);
        return response()->json(['data' => $service], 201);
    }

    public function updateService(Request $request, AgriService $service)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'name_ar' => 'nullable|string|max:255',
            'code' => ['nullable', 'string', 'max:100', Rule::unique('agri_services', 'code')->ignore($service->id)],
            'active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'notes' => 'nullable|string',
        ]);
        $service->update($data);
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
        $contracts = AgriContract::query()
            ->with(['customer', 'salesRepresentative', 'branch', 'treasury', 'plots.location', 'plots.crops.product', 'services.service', 'installments.payments', 'refunds.treasury'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->customer_id))
            ->when($request->filled('search'), fn ($q) => $q->where(function ($w) use ($request) {
                $w->where('contract_number', 'like', '%' . $request->search . '%')
                  ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%' . $request->search . '%'));
            }))
            ->latest('id')
            ->paginate(min((int) $request->get('per_page', 15), 100));

        return response()->json([
            'data' => collect($contracts->items())->map(fn (AgriContract $c) => $this->contractArray($c))->values(),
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
        $data = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'sales_representative_id' => 'nullable|exists:sales_representatives,id',
            'branch_id' => 'nullable|exists:branches,id',
            'treasury_id' => 'required|exists:treasuries,id',
            'currency_id' => 'nullable|exists:currencies,id',
            'budget' => 'required|numeric|min:0',
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_frequency' => 'required|in:monthly,quarterly,half_yearly,yearly',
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
        ]);

        $data['created_by'] = $request->user()?->id;

        try {
            $contract = $this->service->create($data);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->contractArray($contract)], 201);
    }

    public function showContract(AgriContract $contract)
    {
        $contract->load(['customer', 'salesRepresentative', 'branch', 'treasury', 'currency', 'plots.location', 'plots.crops.product', 'services.service', 'installments.payments', 'refunds.treasury']);
        return response()->json(['data' => $this->contractArray($contract)]);
    }

    public function cancelContract(AgriContract $contract)
    {
        try {
            $updated = $this->service->cancel($contract->id);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->contractArray($updated)]);
    }

    public function payInstallment(Request $request, AgriContract $contract)
    {
        $data = $request->validate([
            'installment_id' => 'required|exists:agri_installments,id',
            'amount' => 'required|numeric|gt:0',
            'promised_at' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);
        try {
            $updated = $this->service->payInstallment(
                $contract->id,
                (int) $data['installment_id'],
                (float) $data['amount'],
                $data['promised_at'] ?? null,
                $data['notes'] ?? null,
                $request->user()?->id,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->contractArray($updated)]);
    }

    public function refundContract(Request $request, AgriContract $contract)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'notes' => 'nullable|string|max:1000',
        ]);
        try {
            $updated = $this->service->refund(
                $contract->id,
                (float) $data['amount'],
                $data['notes'] ?? null,
                $request->user()?->id,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->contractArray($updated)]);
    }

    private function contractArray(AgriContract $c): array
    {
        $refundedAmount = $c->relationLoaded('refunds')
            ? (float) $c->refunds->sum('amount')
            : (float) $c->refunds()->sum('amount');
        $installmentCollections = $c->relationLoaded('installments')
            ? $c->installments->sum(fn ($installment) => $installment->relationLoaded('payments')
                ? (float) $installment->payments->sum('amount')
                : (float) $installment->payments()->sum('amount'))
            : (float) $c->installments()->with('payments')->get()->sum(fn ($installment) => $installment->payments->sum('amount'));
        $initialPaymentAmount = max(0, round((float) $c->paid_amount - $installmentCollections, 2));
        $netPaidAmount = round((float) $c->paid_amount - $refundedAmount, 2);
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
            'initial_payment_amount' => $initialPaymentAmount,
            'refunded_amount' => $refundedAmount,
            'net_paid_amount' => $netPaidAmount,
            'crops_total' => (float) $c->crops_total,
            'services_total' => (float) $c->services_total,
            'grand_total' => (float) $c->grand_total,
            'remaining_amount' => $c->status === 'cancelled' ? 0 : round((float) $c->grand_total - $netPaidAmount, 2),
            'payment_frequency' => $c->payment_frequency,
            'start_date' => $c->start_date?->format('Y-m-d'),
            'status' => $c->status,
            'notes' => $c->notes,
            'created_at' => $c->created_at?->format('Y-m-d H:i'),
            'plots' => $c->plots->map(fn ($p) => [
                'id' => $p->id,
                'agri_location_id' => $p->agri_location_id,
                'location_name' => $p->location?->name,
                'plot_number' => $p->plot_number,
                'feddan' => (float) $p->feddan,
                'crops' => $p->crops->map(fn ($cr) => [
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
            'refunds' => ($c->relationLoaded('refunds') ? $c->refunds : collect())->map(fn ($refund) => [
                'id' => $refund->id,
                'amount' => (float) $refund->amount,
                'refunded_at' => $refund->refunded_at?->format('Y-m-d H:i'),
                'treasury_name' => $refund->treasury?->name,
                'notes' => $refund->notes,
                'created_by' => $refund->created_by,
            ])->values(),
            'installments' => $c->installments->map(fn ($i) => [
                'id' => $i->id,
                'sequence' => $i->sequence,
                'due_date' => $i->due_date?->format('Y-m-d'),
                'amount' => (float) $i->amount,
                'paid_amount' => (float) $i->paid_amount,
                'remaining' => round((float) $i->amount - (float) $i->paid_amount, 2),
                'status' => $i->status,
                'paid_at' => $i->paid_at?->format('Y-m-d H:i'),
                'is_extension' => (bool) $i->is_extension,
                'promised_at' => $i->promised_at?->format('Y-m-d H:i'),
                'note' => $i->note,
                'payments' => ($i->relationLoaded('payments') ? $i->payments : collect())->map(fn ($p) => [
                    'id' => $p->id,
                    'amount' => (float) $p->amount,
                    'paid_at' => $p->paid_at?->format('Y-m-d H:i'),
                    'notes' => $p->notes,
                    'created_by' => $p->created_by,
                ])->values(),
            ])->values(),
        ];
    }
}
