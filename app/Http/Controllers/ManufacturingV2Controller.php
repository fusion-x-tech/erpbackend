<?php

namespace App\Http\Controllers;

use App\Manufacturing\Models\BomVersion;
use App\Manufacturing\Models\ManufacturingEquipment;
use App\Manufacturing\Models\ManufacturingOrder;
use App\Manufacturing\Models\ManufacturingOrderStatusHistory;
use App\Manufacturing\Models\ManufacturingStockMovement;
use App\Manufacturing\Models\QualityInspection;
use App\Manufacturing\Services\ManufacturingService;
use App\Manufacturing\Services\ManufacturingUnitConverter;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ManufacturingV2Controller extends Controller
{
    private const BOM_RELATIONS = ['product', 'items.component', 'items.childBom'];
    private const PRODUCT_TYPES = ['good', 'service', 'material', 'semi_finished', 'finished'];

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function service(): ManufacturingService
    {
        return new ManufacturingService(auth()->id(), auth()->user()?->tenant_id);
    }

    private function key(Request $r): string
    {
        $key = trim((string) ($r->input('idempotency_key') ?: $r->header('Idempotency-Key')));
        validator(['idempotency_key' => $key], ['idempotency_key' => 'required|string|max:255'])->validate();
        return $key;
    }

    private function perPage(Request $r, int $default = 25, int $max = 500): int
    {
        return max(1, min($max, $r->integer('per_page', $default)));
    }

    /** يتحقق من أن المخزن ضمن مساحة العمل والفرع المسموح، ويعيد رقم الفرع. */
    private function branchWarehouse(Request $r): ?int
    {
        if (!$r->filled('warehouse_id')) {
            return null;
        }
        $warehouse = DB::table('warehouses')->where('id', $r->warehouse_id)->first();
        abort_unless($warehouse, 404, 'Warehouse not found');

        $tenantId = $r->user()?->tenant_id ?: (app()->bound('currentTenantId') ? app('currentTenantId') : null);
        if ($tenantId && isset($warehouse->tenant_id)) {
            abort_unless((int) $warehouse->tenant_id === (int) $tenantId, 403, 'Warehouse is outside your workspace.');
        }

        $branch = (int) ($r->input('branch_id') ?: $warehouse->branch_id);
        abort_unless((int) $warehouse->branch_id === $branch, 403, 'Warehouse is outside branch');

        $user = $r->user();
        if ($user && !($user->super_admin ?? false) && $user->branch_id) {
            abort_unless((int) $user->branch_id === $branch, 403, 'You may only use your assigned branch.');
        }
        return $branch ?: null;
    }

    /** Users tied to a branch may only touch that branch's orders. */
    private function authorizeOrder(ManufacturingOrder $order): ManufacturingOrder
    {
        $user = auth()->user();
        if ($user && !($user->super_admin ?? false) && $user->branch_id && $order->branch_id) {
            abort_unless((int) $user->branch_id === (int) $order->branch_id, 403, 'You may only use your assigned branch.');
        }
        return $order;
    }

    private function authorizeBranch(Request $request): void
    {
        $user = $request->user();
        $branchId = $request->input('branch_id');
        if ($user && $branchId && !($user->super_admin ?? false) && $user->branch_id) {
            abort_unless((int) $user->branch_id === (int) $branchId, 403, 'You may only use your assigned branch.');
        }
    }

    /** BOM لازم يكون فعالًا، ومن نفس المنتج، وساريًا في تاريخ الأمر. */
    private function assertBomUsable(array $data): void
    {
        if (empty($data['bom_version_id'])) {
            return;
        }
        $bom = BomVersion::findOrFail($data['bom_version_id']);
        abort_unless($bom->status === 'active', 422, 'BOM version is not active.');
        abort_unless((int) $bom->product_id === (int) $data['product_id'], 422, 'BOM version does not belong to the selected product.');

        $on = Carbon::parse($data['planned_at'] ?? now())->toDateString();
        if ($bom->effective_from) {
            abort_if($on < Carbon::parse($bom->effective_from)->toDateString(), 422, 'BOM version is not effective yet on the planned date.');
        }
        if ($bom->effective_to) {
            abort_if($on > Carbon::parse($bom->effective_to)->toDateString(), 422, 'BOM version has expired on the planned date.');
        }
    }

    /* ------------------------------------------------------------------ */
    /* Reports / Overview                                                  */
    /* ------------------------------------------------------------------ */

    public function reports(Request $r)
    {
        $d = $r->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'order_id' => 'nullable|integer',
            'operation_id' => 'nullable|integer',
        ]);
        $base = fn ($q) => $q
            ->when($d['from'] ?? null, fn ($x, $v) => $x->whereDate('created_at', '>=', $v))
            ->when($d['to'] ?? null, fn ($x, $v) => $x->whereDate('created_at', '<=', $v))
            ->when($d['order_id'] ?? null, fn ($x, $v) => $x->where('manufacturing_order_id', $v));

        $scrap = $base(ManufacturingStockMovement::with(['order.product', 'product', 'operation'])->where('movement_type', 'scrap'))
            ->when($d['operation_id'] ?? null, fn ($q, $v) => $q->where('manufacturing_operation_id', $v))
            ->latest()->limit(500)->get();

        $quality = $base(QualityInspection::with(['order.product', 'operation']))
            ->when($d['operation_id'] ?? null, fn ($q, $v) => $q->where('manufacturing_operation_id', $v))
            ->latest()->limit(500)->get();

        $stops = $base(ManufacturingOrderStatusHistory::with('order.product')->where('to_status', 'paused'))
            ->latest()->limit(500)->get();

        $historyByOrder = ManufacturingOrderStatusHistory::whereIn('manufacturing_order_id', $stops->pluck('manufacturing_order_id')->unique())
            ->orderBy('id')->get()->groupBy('manufacturing_order_id');

        $stops->each(function ($stop) use ($historyByOrder): void {
            $next = ($historyByOrder->get($stop->manufacturing_order_id) ?? collect())->first(fn ($event) => $event->id > $stop->id);
            $stop->setAttribute('resumed_at', $next?->created_at);
            $stop->setAttribute('duration_minutes', $next
                ? round($stop->created_at->diffInSeconds($next->created_at) / 60, 2)
                : round($stop->created_at->diffInSeconds(now()) / 60, 2));
            $stop->setAttribute('still_stopped', !$next);
        });

        return response()->json(['data' => [
            'scrap' => $scrap,
            'stops' => $stops,
            'quality' => $quality,
            'summary' => [
                'scrap_quantity' => (float) $scrap->sum('quantity'),
                'stop_events' => $stops->count(),
                'inspection_count' => $quality->count(),
                'rejected_inspections' => $quality->where('result', 'reject')->count(),
                'rework_inspections' => $quality->where('result', 'rework')->count(),
                'stop_minutes' => round((float) $stops->sum('duration_minutes'), 2),
            ],
        ]]);
    }

    public function overview(Request $r)
    {
        $activeOrders = ManufacturingOrder::with(['materials.product'])
            ->whereIn('status', ['planned', 'reserved', 'in_progress', 'quality_hold', 'paused'])
            ->get();

        $service = $this->service();
        $tenantId = auth()->user()?->tenant_id ?? 'global';

        // ✅ Cache لمدة 60 ثانية لتفادي N+1
        $materialShortageCount = Cache::remember(
            "mfg:shortage:{$tenantId}",
            now()->addSeconds(60),
            function () use ($activeOrders, $service) {
                $count = 0;
                foreach ($activeOrders as $order) {
                    $availability = $service->availability($order);
                    $count += count(array_filter(
                        $availability['items'],
                        fn (array $item): bool => $item['shortage'] > 0
                    ));
                }
                return $count;
            }
        );

        $materials = \App\Manufacturing\Models\ManufacturingOrderMaterial::query()
            ->whereIn('manufacturing_order_id', ManufacturingOrder::query()->select('id'));
        $issued = (float) (clone $materials)->sum('issued_quantity');
        $scrapped = (float) (clone $materials)->sum('scrapped_quantity');
        $scrapRate = $issued > 0 ? round($scrapped / $issued * 100, 2) : 0;

        return response()->json(['data' => [
            'kpis' => [
                'active_orders' => $activeOrders->count(),
                'planned_qty' => (float) $activeOrders->sum('planned_quantity'),
                'completed_today' => ManufacturingOrder::whereDate('completed_at', now()->toDateString())->count(),
                'material_shortage' => $materialShortageCount,
                'scrap_rate' => $scrapRate,
            ],
            'orders' => ManufacturingOrder::with('product')->latest()->limit(50)->get(),
            'boms' => BomVersion::with('product')->latest()->limit(50)->get(),
            'products' => Product::query()
                ->where(fn ($query) => $query->whereIn('product_type', ['finished', 'semi_finished', 'good'])->orWhereNull('product_type'))
                ->latest()->limit(100)->get(),
        ]]);
    }

    /* ------------------------------------------------------------------ */
    /* BOM                                                                 */
    /* ------------------------------------------------------------------ */

    public function bomIndex(Request $r)
    {
        $d = $r->validate([
            'per_page' => 'nullable|integer|min:1|max:500',
            'branch_id' => 'nullable|integer',
            'product_id' => 'nullable|integer',
            'status' => ['nullable', Rule::in(['draft', 'active', 'obsolete'])],
        ]);

        return BomVersion::with(self::BOM_RELATIONS)
            ->when($d['branch_id'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
            ->when($d['product_id'] ?? null, fn ($q, $v) => $q->where('product_id', $v))
            ->when($d['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest()
            ->paginate($d['per_page'] ?? 25);
    }

    public function bomStore(Request $r)
    {
        $d = $r->validate([
            'product_id' => 'required|exists:products,id',
            'branch_id' => 'nullable|exists:branches,id',
            'version' => 'required|string|max:50',
            'status' => ['nullable', Rule::in(['draft', 'active'])],
            'yield_quantity' => 'nullable|numeric|gt:0',
            'effective_from' => 'nullable|date',
            'effective_to' => 'nullable|date|after_or_equal:effective_from',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.component_product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.scrap_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.unit' => 'nullable|string|max:32',
            'items.*.output_product_unit_id' => 'nullable|integer',
            'items.*.output_color_id' => 'nullable|integer',
            'items.*.is_optional' => 'nullable|boolean',
            'items.*.specifications' => 'nullable|array',
            'items.*.specifications.width' => 'nullable|numeric|gt:0',
            'items.*.specifications.length' => 'nullable|numeric|gt:0',
            'items.*.specifications.thickness' => 'nullable|numeric|gt:0',
            'items.*.specifications.unit' => 'nullable|string|max:16',
            'items.*.specifications.material_grade' => 'nullable|string|max:100',
            'items.*.specifications.finish' => 'nullable|string|max:100',
            'items.*.parent_item_id' => 'nullable|exists:bom_items,id',
            'items.*.child_bom_version_id' => 'nullable|exists:bom_versions,id',
            'items.*.notes' => 'nullable|string',
        ]);

        // ✅ استنتج branch_id من الـ user لو مش مبعوت
        if (empty($d['branch_id'])) {
            $user = $r->user();
            $d['branch_id'] = $user?->branch_id
                ?: (app()->bound('currentBranchId') ? app('currentBranchId') : null);
        }

        $this->authorizeBranch($r);

        return DB::transaction(function () use ($d) {
            $product = Product::lockForUpdate()->findOrFail($d['product_id']);

            $duplicate = BomVersion::where('product_id', $product->id)
                ->where('version', $d['version'])
                ->where('branch_id', $d['branch_id'] ?? null)
                ->exists();
            abort_if($duplicate, 422, 'This BOM version already exists for the product and branch.');

            $items = $this->normalizeBomItems($d['items'], (int) $product->id);
            unset($d['items']);

            if (($d['status'] ?? 'draft') === 'active') {
                $this->deactivateOthers((int) $product->id, $d['branch_id'] ?? null, null);
            }

            $actorId = auth()->id();
            $creatorId = $actorId && DB::table('users')->where('id', $actorId)->exists() ? $actorId : null;
            $bom = BomVersion::create($d + ['created_by' => $creatorId]);
            foreach ($items as $item) {
                $bom->items()->create($item);
            }
            return response()->json($bom->load(self::BOM_RELATIONS), 201);
        });
    }

    public function bomShow(BomVersion $bomVersion)
    {
        return $bomVersion->load(self::BOM_RELATIONS);
    }

    public function bomUpdate(Request $r, BomVersion $bomVersion)
    {
        abort_if($bomVersion->status === 'active' || $bomVersion->orders()->exists(), 422, 'BOM revisions used by orders or active are immutable; create a new version.');

        $d = $r->validate([
            'version' => 'sometimes|string|max:50',
            'status' => ['sometimes', Rule::in(['draft', 'active', 'obsolete'])],
            'yield_quantity' => 'sometimes|numeric|gt:0',
            'effective_from' => 'nullable|date',
            'effective_to' => 'nullable|date|after_or_equal:effective_from',
            'notes' => 'nullable|string',
            'items' => 'sometimes|array|min:1',
            'items.*.component_product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.scrap_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.unit' => 'nullable|string|max:32',
            'items.*.output_product_unit_id' => 'nullable|integer',
            'items.*.output_color_id' => 'nullable|integer',
            'items.*.is_optional' => 'nullable|boolean',
            'items.*.specifications' => 'nullable|array',
            'items.*.specifications.width' => 'nullable|numeric|gt:0',
            'items.*.specifications.length' => 'nullable|numeric|gt:0',
            'items.*.specifications.thickness' => 'nullable|numeric|gt:0',
            'items.*.specifications.unit' => 'nullable|string|max:16',
            'items.*.specifications.material_grade' => 'nullable|string|max:100',
            'items.*.specifications.finish' => 'nullable|string|max:100',
            'items.*.child_bom_version_id' => 'nullable|exists:bom_versions,id',
        ]);

        return DB::transaction(function () use ($d, $bomVersion) {
            if (isset($d['version']) && $d['version'] !== $bomVersion->version) {
                $duplicate = BomVersion::where('product_id', $bomVersion->product_id)
                    ->where('branch_id', $bomVersion->branch_id)
                    ->where('version', $d['version'])
                    ->where('id', '!=', $bomVersion->id)
                    ->exists();
                abort_if($duplicate, 422, 'This BOM version already exists for the product and branch.');
            }

            $items = isset($d['items']) ? $this->normalizeBomItems($d['items'], (int) $bomVersion->product_id) : null;
            unset($d['items']);

            if (($d['status'] ?? null) === 'active') {
                $this->deactivateOthers((int) $bomVersion->product_id, $bomVersion->branch_id, (int) $bomVersion->id);
            }

            $bomVersion->update($d);
            if ($items !== null) {
                $bomVersion->items()->delete();
                foreach ($items as $item) {
                    $bomVersion->items()->create($item);
                }
            }
            return $bomVersion->load(self::BOM_RELATIONS);
        });
    }

    /** تفعيل مسودة: يُوقف الإصدار الفعال السابق لنفس المنتج والفرع. */
    public function bomActivate(BomVersion $bomVersion)
    {
        abort_unless($bomVersion->status === 'draft', 422, 'Only draft BOM versions can be activated.');
        abort_unless($bomVersion->items()->exists(), 422, 'BOM has no components.');

        return DB::transaction(function () use ($bomVersion) {
            $this->deactivateOthers((int) $bomVersion->product_id, $bomVersion->branch_id, (int) $bomVersion->id);
            $bomVersion->update(['status' => 'active']);
            return $bomVersion->load(self::BOM_RELATIONS);
        });
    }

    /** إيقاف إصدار فعال دون حذفه (الأوامر الحالية تحتفظ ببياناتها). */
    public function bomObsolete(BomVersion $bomVersion)
    {
        abort_if($bomVersion->status === 'obsolete', 422, 'BOM is already obsolete.');
        $bomVersion->update(['status' => 'obsolete']);
        return $bomVersion->fresh(self::BOM_RELATIONS);
    }

    public function bomDestroy(BomVersion $bomVersion)
    {
        abort_if($bomVersion->status === 'active' || $bomVersion->orders()->exists(), 422, 'Active or used BOM revisions are immutable');
        $bomVersion->delete();
        return response()->noContent();
    }

    private function deactivateOthers(int $productId, $branchId, ?int $exceptId): void
    {
        BomVersion::where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('status', 'active')
            ->update(['status' => 'obsolete']);
    }

    private function normalizeBomItems(array $items, int $outputProductId): array
    {
        $normalized = [];

        // ✅ Cycle detection
        $componentIds = collect($items)
            ->pluck('component_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertNoCycle($outputProductId, $componentIds);

        foreach ($items as $item) {
            $component = Product::findOrFail($item['component_product_id']);

            abort_if((int) $component->id === $outputProductId, 422, 'A product cannot be a component of its own BOM.');

            // ✅ اقبل null كـ material ضمنياً
            $componentType = $component->product_type ?? 'material';
            abort_unless(
                in_array($componentType, ['material', 'semi_finished'], true),
                422,
                'BOM components must be an inventory material or a semi-finished product.'
            );

            $baseUnit  = $component->base_unit;
            $stockUnit = $component->stock_unit;
            $sourceUnit = !empty($item['unit']) ? $item['unit'] : ($baseUnit ?: $stockUnit);
            abort_unless($sourceUnit, 422, "Set a base or stock unit on product {$component->name} before adding it to a BOM.");

            // ✅ تحويل الكمية فعلياً من وحدة الإدخال إلى وحدة المخزون
            try {
                $convertedQuantity = ManufacturingUnitConverter::convert(
                    (float) $item['quantity'],
                    $sourceUnit,
                    $stockUnit ?: $baseUnit,
                    $baseUnit,
                    $stockUnit,
                    $component->conversion_factor !== null ? (float) $component->conversion_factor : null,
                );
            } catch (\RuntimeException $exception) {
                abort(422, $exception->getMessage());
            }

            // Validation للـ variant rules
            if (!empty($item['output_color_id']) && empty($item['output_product_unit_id'])) {
                abort(422, 'A BOM color rule must also select a product size or unit.');
            }
            if (!empty($item['output_product_unit_id'])) {
                $unitExists = DB::table('product_units')
                    ->where('id', $item['output_product_unit_id'])
                    ->where('product_id', $outputProductId)
                    ->exists();
                abort_unless($unitExists, 422, 'BOM variant rules must use a size or unit configured on the finished product.');
            }
            if (!empty($item['output_color_id'])) {
                $colorExists = DB::table('product_unit_colors')
                    ->where('product_unit_id', $item['output_product_unit_id'])
                    ->where('color_id', $item['output_color_id'])
                    ->exists();
                abort_unless($colorExists, 422, 'BOM variant rules must use a color configured for the selected product size.');
            }

            $normalized[] = [
                'component_product_id'   => (int) $component->id,
                'quantity'               => $convertedQuantity,
                'scrap_percent'          => (float) ($item['scrap_percent'] ?? 0),
                'unit'                   => $stockUnit ?: $baseUnit,
                'child_bom_version_id'   => $item['child_bom_version_id'] ?? null,
                'parent_item_id'         => $item['parent_item_id'] ?? null,
                'output_product_unit_id' => $item['output_product_unit_id'] ?? null,
                'output_color_id'        => $item['output_color_id'] ?? null,
                'is_optional'            => (bool) ($item['is_optional'] ?? false),
                'specifications'         => $item['specifications'] ?? null,
                'notes'                  => $item['notes'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * ✅ يمنع cycle: لو المنتج النهائي يظهر كـ component (مباشر أو غير مباشر).
     */
    private function assertNoCycle(int $outputProductId, array $componentIds): void
    {
        if (in_array($outputProductId, $componentIds, true)) {
            abort(422, 'A product cannot be a component of its own BOM (direct or via sub-BOM).');
        }

        $visited = [];
        $stack = $componentIds;

        while (!empty($stack)) {
            $current = array_pop($stack);

            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;

            if ($current === $outputProductId) {
                abort(422, 'A product cannot be a component of its own BOM (cycle detected via sub-BOM).');
            }

            $childBomIds = DB::table('bom_items')
                ->whereIn('bom_version_id', function ($q) use ($current) {
                    $q->select('id')
                      ->from('bom_versions')
                      ->where('product_id', $current);
                })
                ->pluck('component_product_id')
                ->all();

            foreach ($childBomIds as $childId) {
                if (!isset($visited[(int) $childId])) {
                    $stack[] = (int) $childId;
                }
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Products                                                            */
    /* ------------------------------------------------------------------ */

    public function productIndex(Request $r)
    {
        $d = $r->validate([
            'per_page' => 'nullable|integer|min:1|max:500',
            'search' => 'nullable|string|max:100',
            'types' => 'nullable|string|max:200',
        ]);
        $types = collect(explode(',', (string) ($d['types'] ?? '')))
            ->map(fn ($t) => trim($t))
            ->filter(fn ($t) => in_array($t, self::PRODUCT_TYPES, true))
            ->values();

        return Product::with(['units.unit', 'units.colors.color'])
            ->when(
                $types->isNotEmpty(),
                fn ($q) => $q->whereIn('product_type', $types->all()),
                fn ($q) => $q->where(fn ($w) => $w->whereIn('product_type', self::PRODUCT_TYPES)->orWhereNull('product_type'))
            )
            ->when($d['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->orderBy('name')
            ->paginate($d['per_page'] ?? 250);
    }

    public function productStore(Request $r)
    {
        $d = $r->validate([
            'name' => 'required|string',
            'sku' => 'nullable|string',
            'product_type' => ['required', Rule::in(self::PRODUCT_TYPES)],
            'stock_unit' => 'nullable|string',
            'base_unit' => 'nullable|string',
            'conversion_factor' => 'nullable|numeric|gt:0',
            'tracking' => ['nullable', Rule::in(['none', 'lot', 'serial'])],
            'dimensions' => 'nullable|array',
            'price' => 'nullable|numeric',
            'cost' => 'nullable|numeric',
        ]);
        return Product::create($d);
    }

    public function productUpdate(Request $r, Product $product)
    {
        $d = $r->validate([
            'name' => 'sometimes|string',
            'product_type' => [Rule::in(self::PRODUCT_TYPES)],
            'stock_unit' => 'nullable|string',
            'base_unit' => 'nullable|string',
            'conversion_factor' => 'nullable|numeric|gt:0',
            'tracking' => [Rule::in(['none', 'lot', 'serial'])],
            'dimensions' => 'nullable|array',
        ]);
        $product->update($d);
        return $product->fresh();
    }

    /* ------------------------------------------------------------------ */
    /* Equipment                                                           */
    /* ------------------------------------------------------------------ */

    public function equipmentIndex(Request $r)
    {
        $d = $r->validate([
            'per_page' => 'nullable|integer|min:1|max:500',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);
        $this->authorizeBranch($r);
        return ManufacturingEquipment::when($d['branch_id'] ?? null, fn ($q, $branchId) => $q->where('branch_id', $branchId))
            ->latest()->paginate($d['per_page'] ?? 25);
    }

    public function equipmentStore(Request $r)
    {
        $d = $r->validate([
            'code' => 'required|string|max:100|unique:manufacturing_equipment,code',
            'name' => 'required|string|max:255',
            'branch_id' => 'nullable|exists:branches,id',
            'status' => ['nullable', Rule::in(['available', 'maintenance', 'inactive'])],
            'hourly_rate' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);
        $this->authorizeBranch($r);
        return ManufacturingEquipment::create($d);
    }

    public function equipmentUpdate(Request $r, ManufacturingEquipment $equipment)
    {
        $d = $r->validate([
            'name' => 'sometimes|string|max:255',
            'status' => ['sometimes', Rule::in(['available', 'maintenance', 'inactive'])],
            'branch_id' => 'nullable|exists:branches,id',
            'hourly_rate' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);
        $this->authorizeBranch($r);
        $equipment->update($d);
        return $equipment->fresh();
    }

    public function equipmentDestroy(ManufacturingEquipment $equipment)
    {
        abort_if(
            \App\Manufacturing\Models\ManufacturingOperation::where('equipment_id', $equipment->id)
                ->where('status', 'in_progress')
                ->exists(),
            422,
            'This equipment is running a production operation.'
        );
        $equipment->delete();
        return response()->noContent();
    }

    /* ------------------------------------------------------------------ */
    /* Orders                                                              */
    /* ------------------------------------------------------------------ */

    public function orderIndex(Request $r)
    {
        $user = $r->user();
        $ownBranch = $user && !($user->super_admin ?? false) ? $user->branch_id : null;

        return ManufacturingOrder::with(['product', 'productUnit.unit', 'color', 'materials', 'operations'])
            ->when($r->branch_id, fn ($q) => $q->where('branch_id', $r->branch_id))
            ->when($ownBranch, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $ownBranch)->orWhereNull('branch_id')))
            ->latest()->limit(500)->get();
    }

    public function orderStore(Request $r)
    {
        $payload = $r->all();
        if (isset($payload['quantity']) && !isset($payload['planned_quantity'])) {
            $payload['planned_quantity'] = $payload['quantity'];
        }
        $d = validator($payload, [
            'product_id' => 'required|exists:products,id',
            'bom_version_id' => 'nullable|exists:bom_versions,id',
            'branch_id' => 'nullable|exists:branches,id',
            'warehouse_id' => 'required|exists:warehouses,id',
            'source_invoice_id' => 'nullable|exists:invoices,id',
            'source_invoice_item_id' => 'nullable|exists:invoice_items,id',
            'source_sales_order_id' => 'nullable|integer',
            'planned_quantity' => 'required|numeric|gt:0',
            'product_unit_id' => 'nullable|integer',
            'color_id' => 'nullable|integer',
            'dimensions' => 'nullable|array',
            'dimensions.width' => 'nullable|numeric|gt:0',
            'dimensions.height' => 'nullable|numeric|gt:0',
            'dimensions.depth' => 'nullable|numeric|gt:0',
            'dimensions.unit' => 'nullable|string|max:16',
            'planned_at' => 'nullable|date',
            'operations' => 'nullable|array',
            'operations.*.name' => 'required|string',
            'operations.*.sequence' => 'nullable|integer|min:1',
            'operations.*.equipment_id' => 'nullable|exists:manufacturing_equipment,id',
            'operations.*.planned_minutes' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ])->validate();

        $product = Product::findOrFail($d['product_id']);
        abort_unless(
            in_array($product->product_type ?? 'material', ['good', 'finished', 'semi_finished'], true),
            422,
            'Only finished or semi-finished products can be manufactured.'
        );

        $d['branch_id'] = $this->branchWarehouse($r) ?? ($d['branch_id'] ?? null);
        $this->assertBomUsable($d);

        return response()->json($this->service()->createOrderIdempotently($d, $this->key($r)), 201);
    }

    public function orderPreview(Request $r)
    {
        $d = $r->validate([
            'product_id' => 'required|integer|exists:products,id',
            'bom_version_id' => 'required|integer|exists:bom_versions,id',
            'planned_quantity' => 'required|numeric|gt:0',
            'product_unit_id' => 'nullable|integer',
            'color_id' => 'nullable|integer',
        ]);
        return response()->json(['data' => $this->service()->previewRequirements(
            (int) $d['product_id'],
            (int) $d['bom_version_id'],
            (float) $d['planned_quantity'],
            isset($d['product_unit_id']) ? (int) $d['product_unit_id'] : null,
            isset($d['color_id']) ? (int) $d['color_id'] : null,
        )]);
    }

    public function orderFromInvoice(Request $r, int $invoice)
    {
        $d = $r->validate([
            'invoice_item_id' => 'required|integer',
            'warehouse_id' => 'required|exists:warehouses,id',
            'product_unit_id' => 'nullable|integer',
            'color_id' => 'nullable|integer',
            'planned_at' => 'nullable|date',
            'notes' => 'nullable|string',
            'operations' => 'nullable|array',
            'operations.*.name' => 'required|string',
            'operations.*.sequence' => 'nullable|integer|min:1',
            'operations.*.equipment_id' => 'nullable|exists:manufacturing_equipment,id',
            'operations.*.planned_minutes' => 'nullable|numeric|min:0',
        ]);
        $r->merge(['warehouse_id' => $d['warehouse_id']]);
        $this->branchWarehouse($r);

        return response()->json($this->service()->createOrderFromInvoiceIdempotently(
            $invoice,
            $d['invoice_item_id'],
            $d['warehouse_id'],
            $d['operations'] ?? [],
            isset($d['product_unit_id']) ? (int) $d['product_unit_id'] : null,
            isset($d['color_id']) ? (int) $d['color_id'] : null,
            $d['planned_at'] ?? null,
            $d['notes'] ?? null,
            $this->key($r),
        ), 201);
    }

    public function orderShow(ManufacturingOrder $manufacturingOrder)
    {
        return $this->authorizeOrder($manufacturingOrder)->load([
            'product', 'productUnit.unit', 'color', 'bomVersion', 'materials.product',
            'operations', 'statusHistory', 'movements', 'costs', 'qualityInspections',
        ]);
    }

    public function availability(ManufacturingOrder $o) { return $this->service()->availability($this->authorizeOrder($o)); }
    public function start(Request $r, ManufacturingOrder $o) { return $this->service()->start($this->authorizeOrder($o), $this->key($r)); }
    public function resume(Request $r, ManufacturingOrder $o) { return $this->service()->resume($this->authorizeOrder($o), $this->key($r)); }
    public function reserve(Request $r, ManufacturingOrder $o) { return $this->service()->reserve($this->authorizeOrder($o), $this->key($r)); }
    public function cancel(Request $r, ManufacturingOrder $o) { return $this->service()->cancel($this->authorizeOrder($o), $this->key($r)); }
    public function close(Request $r, ManufacturingOrder $o) { return $this->service()->close($this->authorizeOrder($o), $this->key($r)); }

    public function pause(Request $r, ManufacturingOrder $o)
    {
        $d = $r->validate(['reason' => 'required|string|min:3|max:2000']);
        return $this->service()->pause($this->authorizeOrder($o), $d['reason'], $this->key($r));
    }

    public function issue(Request $r, ManufacturingOrder $o)
    {
        $d = $r->validate([
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);
        return $this->service()->issue($this->authorizeOrder($o), $d['items'], $this->key($r));
    }

    public function returnMaterial(Request $r, ManufacturingOrder $o)
    {
        $d = $r->validate([
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);
        return $this->service()->returnMaterial($this->authorizeOrder($o), $d['items'], $this->key($r));
    }

    public function scrap(Request $r, ManufacturingOrder $o)
    {
        $d = $r->validate([
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'operation_id' => 'nullable|integer',
            'reason' => 'required|string|min:3|max:500',
        ]);
        return $this->service()->scrap(
            $this->authorizeOrder($o),
            $d['items'],
            $this->key($r),
            $d['operation_id'] ?? null,
            $d['reason']
        );
    }

    public function operation(Request $r, ManufacturingOrder $o, int $operation)
    {
        $d = $r->validate([
            'action' => ['required', Rule::in(['start', 'complete', 'labor', 'machine'])],
            'actual_minutes' => 'nullable|numeric|gt:0',
            'minutes' => 'required_if:action,labor,machine|numeric|gt:0',
            'cost' => 'prohibited',
        ]);
        return $this->service()->operation($this->authorizeOrder($o), $operation, $d['action'], $d, $this->key($r));
    }

    public function quality(Request $r, ManufacturingOrder $o)
    {
        $d = $r->validate([
            'result' => ['required', Rule::in(['pass', 'reject', 'rework'])],
            'quantity' => 'nullable|numeric|gt:0',
            'manufacturing_operation_id' => 'nullable|exists:manufacturing_operations,id',
            'reason' => 'required_unless:result,pass|nullable|string|min:3',
        ]);
        return $this->service()->quality($this->authorizeOrder($o), $d, $this->key($r));
    }

    public function receive(Request $r, ManufacturingOrder $o)
    {
        $d = $r->validate(['quantity' => 'required|numeric|gt:0']);
        return $this->service()->receive($this->authorizeOrder($o), $d['quantity'], $this->key($r));
    }
}