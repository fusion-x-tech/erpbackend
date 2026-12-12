<?php

namespace App\Http\Controllers;

use App\Helpers\JsonResponse;
use App\Http\Requests\ProductRequest;
use App\Http\Requests\ProductUpdateRequest;
use App\Http\Resources\ProductResource;
use App\Imports\ProductImport;
use App\Interfaces\ProductRepositoryInterface;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Product;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\InvoiceItem;
use App\Models\ProductUnit;
use App\Models\ProductUnitColor;
use App\Models\ProductWarehouse;
use App\Models\ProductBranchPrice;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Services\InventoryMovementService;

class ProductController extends BaseController
{

    protected mixed $crudRepository;

    public function __construct(ProductRepositoryInterface $pattern)
    {
        $this->crudRepository = $pattern;
    }

    public function quickEditIndex(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Product::query()->select([
            'products.id', 'products.name', 'products.sku', 'products.barcode',
            'products.stock', 'products.price', 'products.cost',
        ]);
        if (Schema::hasColumn('products', 'name_ar')) {
            $query->addSelect('products.name_ar');
        }
        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('products.name', 'LIKE', '%' . $search . '%')
                    ->orWhere('products.sku', 'LIKE', '%' . $search . '%')
                    ->orWhere('products.barcode', 'LIKE', '%' . $search . '%');
                if (Schema::hasColumn('products', 'name_ar')) {
                    $builder->orWhere('products.name_ar', 'LIKE', '%' . $search . '%');
                }
            });
        }

        $products = $query->orderBy('products.name')->paginate(10);
        $rows = collect($products->items())->map(static fn (Product $product): array => [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'name_ar' => $product->name_ar,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'stock' => (float) $product->stock,
            'price' => (float) $product->price,
            'cost' => (float) $product->cost,
        ])->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => 10,
                'total' => $products->total(),
            ],
        ]);
    }

    public function quickEditUpdate(Request $request, Product $product, InventoryMovementService $movements)
    {
        $data = $request->validate([
            'stock' => ['sometimes', 'numeric', 'min:0'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'cost' => ['sometimes', 'numeric', 'min:0'],
        ]);
        if ($data === []) {
            return response()->json(['message' => 'Submit at least one value to update.'], 422);
        }

        $updated = DB::transaction(function () use ($request, $product, $data, $movements): Product {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $tenantId = (int) ($lockedProduct->tenant_id ?: auth()->user()?->tenant_id ?: 0);

            if (array_key_exists('stock', $data)) {
                $warehouseStocks = DB::table('product_warehouse')
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->get(['warehouse_id', 'stock']);
                $warehouseTotal = (float) $warehouseStocks->sum(fn ($row) => (float) $row->stock);
                if ($warehouseStocks->isNotEmpty() && abs($warehouseTotal - (float) $lockedProduct->stock) > 0.001) {
                    $message = str_starts_with((string) $request->getLocale(), 'ar')
                        ? 'رصيد المنتج لا يطابق مجموع أرصدة المخازن. سوِّ الأرصدة أولاً ثم أعد المحاولة.'
                        : 'Product stock does not match the warehouse balances. Reconcile inventory before trying again.';
                    abort(409, $message);
                }
                $currentStock = $warehouseStocks->isNotEmpty()
                    ? $warehouseTotal
                    : (float) $lockedProduct->stock;
                $targetStock = round((float) $data['stock'], 3);
                $delta = round($targetStock - $currentStock, 3);
                $unitCost = (float) ($data['cost'] ?? $lockedProduct->cost ?? 0);

                $applyAdjustment = function (float $quantityDelta, ?int $warehouseId) use ($lockedProduct, $tenantId, $unitCost, $movements): void {
                    if (abs($quantityDelta) < 0.0005) return;
                    $movements->apply([
                        'product_id' => $lockedProduct->id,
                        'warehouse_id' => $warehouseId,
                        'branch_id' => $lockedProduct->branch_id ?: auth()->user()?->branch_id,
                        'movement_type' => 'inventory_adjustment',
                        'quantity_delta' => $quantityDelta,
                        'unit_cost' => $unitCost,
                        'track_variant_stock' => false,
                        'notes' => 'Quick product quantity adjustment',
                    ], $tenantId > 0 ? $tenantId : null);
                };

                if ($delta > 0) {
                    $warehouseId = $warehouseStocks->first()?->warehouse_id;
                    if (!$warehouseId && $tenantId > 0) {
                        $warehouseQuery = Warehouse::withoutGlobalScopes()->where('tenant_id', $tenantId);
                        if ($lockedProduct->branch_id) {
                            $warehouseQuery->where('branch_id', $lockedProduct->branch_id);
                        }
                        $warehouseId = $warehouseQuery->orderByDesc('main_branch')->orderBy('id')->value('id');
                    }
                    $applyAdjustment($delta, $warehouseId ? (int) $warehouseId : null);
                } elseif ($delta < 0 && $warehouseStocks->isNotEmpty()) {
                    $remaining = abs($delta);
                    foreach ($warehouseStocks->sortByDesc('stock') as $warehouseStock) {
                        if ($remaining <= 0) break;
                        $available = max(0, (float) $warehouseStock->stock);
                        $decrease = min($available, $remaining);
                        if ($decrease > 0) {
                            $applyAdjustment(-$decrease, (int) $warehouseStock->warehouse_id);
                            $remaining = round($remaining - $decrease, 3);
                        }
                    }
                    if ($remaining > 0) {
                        throw new \RuntimeException('Warehouse stock totals changed while applying this adjustment. Refresh and try again.');
                    }
                } else {
                    $applyAdjustment($delta, null);
                }
            }

            $productUpdates = [];
            if (array_key_exists('price', $data)) $productUpdates['price'] = round((float) $data['price'], 2);
            if (array_key_exists('cost', $data)) $productUpdates['cost'] = round((float) $data['cost'], 2);
            if ($productUpdates !== []) {
                $lockedProduct->update($productUpdates);
                if (array_key_exists('cost', $data)) {
                    DB::table('product_warehouse')
                        ->where('product_id', $lockedProduct->id)
                        ->update(['cost' => round((float) $data['cost'], 2), 'updated_at' => now()]);
                }
            }

            return $lockedProduct->refresh();
        });

        return response()->json([
            'result' => 'Success',
            'message' => 'Product quick update saved.',
            'data' => [
                'id' => (int) $updated->id,
                'stock' => (float) $updated->stock,
                'price' => (float) $updated->price,
                'cost' => (float) $updated->cost,
            ],
        ]);
    }


/**
 * المنتجات القابلة للشراء فقط (بدون الخدمات).
 * تُستخدم في شاشات المشتريات.
 */
public function purchasable(Request $request)
{
    try {
        $query = Product::query()
            ->purchasable() // ✅ استبعاد الخدمات
            ->with(['units', 'media', 'category']);

        // البحث جاي من filters.name (زي باقي الـ endpoints)
        $filters = $request->input('filters', []);
        if (!empty($filters['name'])) {
            $name = trim((string) $filters['name']);
            $hasArabicNameColumn = Schema::hasColumn('products', 'name_ar');
            $query->where(function ($q) use ($name, $hasArabicNameColumn) {
                $q->where('name', 'LIKE', '%' . $name . '%');
                if ($hasArabicNameColumn) {
                    $q->orWhere('name_ar', 'LIKE', '%' . $name . '%');
                }
            });
        }

        if (!empty($filters['sku'])) {
            $query->where('sku', 'LIKE', '%' . trim((string) $filters['sku']) . '%');
        }

        if (!empty($filters['barcode'])) {
            $barcode = trim((string) $filters['barcode']);
            $query->where(function ($q) use ($barcode) {
                $q->where('barcode', 'LIKE', '%' . $barcode . '%')
                  ->orWhereHas('units', function ($unitQuery) use ($barcode) {
                      $unitQuery->where('barcode', 'LIKE', '%' . $barcode . '%');
                  });
            });
        }

        if (array_key_exists('active', $filters)) {
            $query->where('active', filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN));
        } else {
            $query->where('active', true);
        }

        // فلترة بالفرع
        if ($branchId = $request->input('filters.branch_id')) {
            $query->where('branch_id', (int) $branchId);
        }

        $orderBy = $request->input('orderBy', 'name');
        $direction = strtolower($request->input('orderByDirection', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($orderBy, $direction);

        // pagination
        if ($request->boolean('paginate', false)) {
            $perPage = (int) $request->input('perPage', 50);
            $products = $query->paginate($perPage);

            return response()->json([
                'data'   => \App\Http\Resources\ProductResource::collection($products->items()),
                'meta'   => [
                    'current_page' => $products->currentPage(),
                    'last_page'    => $products->lastPage(),
                    'per_page'     => $products->perPage(),
                    'total'        => $products->total(),
                ],
                'result'  => 'Success',
                'message' => 'Purchasable products fetched successfully',
                'status'  => 200,
            ]);
        }

        $products = $query->get();

        return response()->json([
            'data'    => \App\Http\Resources\ProductResource::collection($products),
            'result'  => 'Success',
            'message' => 'Purchasable products fetched successfully',
            'status'  => 200,
        ]);

    } catch (\Throwable $e) {
        return response()->json([
            'result'  => 'Error',
            'message' => $e->getMessage(),
            'status'  => 500,
        ], 500);
    }
}


public function index(Request $request)
{
    try {
        $filters = $request->input('filters', []);

        $query = Product::query()
            ->with(['category', 'units.colors', 'warehouses', 'automotiveService', 'branchPrices', 'prices']);
        if (\App\Models\BaseModel::userHasAllBranchAccess($request->user())) {
            $query->withoutGlobalScope('branch');
        }

        // ───────── البحث النصي ─────────
        if (!empty($filters['name'])) {
            $name = trim((string) $filters['name']);
            $hasArabicNameColumn = Schema::hasColumn('products', 'name_ar');
            $query->where(function ($q) use ($name, $hasArabicNameColumn) {
                $q->where('name', 'LIKE', '%' . $name . '%');
                if ($hasArabicNameColumn) {
                    $q->orWhere('name_ar', 'LIKE', '%' . $name . '%');
                }
            });
        }

        if (!empty($filters['sku'])) {
            $query->where('sku', 'LIKE', '%' . trim((string) $filters['sku']) . '%');
        }

        if (!empty($filters['barcode'])) {
            $barcode = trim((string) $filters['barcode']);
            $query->where(function ($q) use ($barcode) {
                $q->where('barcode', 'LIKE', '%' . $barcode . '%')
                    ->orWhereHas('units', function ($unitQuery) use ($barcode) {
                        $unitQuery->where('barcode', 'LIKE', '%' . $barcode . '%');
                    });
            });
        }

        // ───────── المخزن الرئيسي (fallback) ─────────
        $tenantId = (int) ($request->user()?->tenant_id
            ?: (app()->bound('currentTenantId') ? app('currentTenantId') : 0));

        $mainWarehouseId = (int) \App\Models\Warehouse::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderByDesc('main_branch')
            ->orderBy('id')
            ->value('id');

        // ───────── فلتر المخزن ─────────
        $warehouseFilterId = (int) ($filters['stock_warehouse_id'] ?? $filters['warehouse_id'] ?? 0);

        if ($warehouseFilterId) {
            $query->where(function ($q) use ($warehouseFilterId, $mainWarehouseId) {
                // منتجات ليها صف في المخزن المختار
                $q->whereIn(
                    'products.id',
                    ProductWarehouse::withoutGlobalScopes()
                        ->where('warehouse_id', $warehouseFilterId)
                        ->select('product_id')
                );

                // منتجات مالهاش أي صف مخزن: تتحسب على المخزن الرئيسي
                if ($warehouseFilterId === $mainWarehouseId) {
                    $q->orWhereNotIn(
                        'products.id',
                        ProductWarehouse::withoutGlobalScopes()->select('product_id')
                    );
                }
            });
        }

        // ───────── باقي الفلاتر ─────────
        if (!empty($filters['category_id'])) {
            $query->where('category_id', (int) $filters['category_id']);
        }

        if (array_key_exists('active', $filters)) {
            $query->where('active', filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (array_key_exists('beginning_balance', $filters)) {
            $query->where('beginning_balance', filter_var($filters['beginning_balance'], FILTER_VALIDATE_BOOLEAN));
        }

        $orderBy = $request->input('orderBy', 'id');
        $direction = strtolower($request->input('orderByDirection', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($orderBy, $direction);

        $products = $query->get();

        // ───────── سعر الفرع ─────────
        $priceBranchId = !empty($filters['branch_id'])
            ? (int) $filters['branch_id']
            : ((int) ($request->user()?->branch_id ?: (app()->bound('currentBranchId') ? app('currentBranchId') : 0)) ?: null);

        if ($priceBranchId) {
            $products->each(function (Product $product) use ($priceBranchId): void {
                $override = $product->branchPrices->firstWhere('branch_id', $priceBranchId);
                $overridePrice = (float) ($override?->price ?? 0);
                $product->setAttribute('display_price', $overridePrice > 0 ? $overridePrice : (float) ($product->price ?? 0));
            });
        }

        // ───────── كميات كل المخازن (استعلام واحد) ─────────
        $stocksByProduct = ProductWarehouse::withoutGlobalScopes()
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['product_id', 'warehouse_id', 'stock'])
            ->groupBy('product_id');

        $data = $products->map(function (Product $product) use ($stocksByProduct, $warehouseFilterId, $mainWarehouseId) {
            $map = ($stocksByProduct[$product->id] ?? collect())
                ->mapWithKeys(fn ($pw) => [(int) $pw->warehouse_id => (float) $pw->stock])
                ->all();

            $row = (new ProductResource($product))->resolve();

            $row['warehouse_stocks'] = (object) $map;
            $row['warehouse_ids']    = array_map('intval', array_keys($map));

            // الإجمالي: مجموع المخازن لو للمنتج صفوف، وإلا القيمة المسجلة
            if (!empty($map)) {
                $row['stock'] = (float) array_sum($map);
            }

            // كمية المخزن المختار
            if ($warehouseFilterId) {
                if (array_key_exists($warehouseFilterId, $map)) {
                    $row['display_stock'] = $map[$warehouseFilterId];
                } elseif (empty($map) && $warehouseFilterId === $mainWarehouseId) {
                    // مالوش مخزن: نعرض stock المنتج نفسه
                    $row['display_stock'] = (float) ($product->stock ?? 0);
                } else {
                    $row['display_stock'] = 0.0;
                }
            }

            return $row;
        })->values();

        return response()->json(array_merge(['data' => $data], JsonResponse::success()));
    } catch (Exception $e) {
        return JsonResponse::respondError($e->getMessage());
    }
}

public function lowStockAlerts(Request $request)
{
    try {
        $products = Product::query()
            ->whereColumn('stock', '<=', DB::raw('CASE WHEN reorder_level > 0 THEN reorder_level ELSE 5 END'))
            ->orderBy('stock')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'stock', 'reorder_level', 'updated_at']);

        $data = $products->map(function (Product $product): array {
            $threshold = (int) ($product->reorder_level > 0 ? $product->reorder_level : 5);
            return [
                'id' => $product->id,
                'product' => ['id' => $product->id, 'name' => $product->name, 'name_ar' => $product->name_ar, 'sku' => $product->sku],
                'current_quantity' => (int) ($product->stock ?? 0),
                'threshold_quantity' => $threshold,
                'alert_type' => (int) ($product->stock ?? 0) <= 0 ? 'out_of_stock' : 'low_stock',
                'created_at' => $product->updated_at,
            ];
        })->values();

        return response()->json(['status' => true, 'data' => $data]);
    } catch (Exception $e) {
        return JsonResponse::respondError($e->getMessage());
    }
}

public function show(Product $product): ?\Illuminate\Http\JsonResponse
{
    try {
        $stocks = DB::table('product_warehouse')
            ->where('product_id', $product->id)
            ->get(['warehouse_id', 'stock'])
            ->groupBy('warehouse_id')
            ->map(fn ($group) => (float) $group->sum('stock'))
            ->all();

        $product->load(['units.colors', 'branchPrices', 'warehouses', 'prices']);

        $row = (new ProductResource($product))->resolve();

        $row['warehouse_stocks'] = (object) $stocks;
        $row['warehouse_ids']    = array_map('intval', array_keys($stocks));

        if (!empty($stocks)) {
            $row['stock'] = (float) array_sum($stocks);
        }

        return response()->json([
            'result'  => 'Success',
            'message' => 'Item Fetched Successfully',
            'data'    => $row,
            'status'  => 200,
        ]);
    } catch (Exception $e) {
        return JsonResponse::respondError($e->getMessage());
    }
}


   public function store(ProductRequest $request)
{
    DB::beginTransaction();

    try {
        $data = $request->validated();

        $product = $this->crudRepository->create(
    collect($data)->except(['units', 'prices', 'warehouse_ids', 'warehouse_stocks', 'branch_ids', 'branch_id', 'branch_prices'])->toArray()
);
        $branchId = $this->resolveProductBranchId($request, $data);
        $canManageAllBranches = \App\Models\BaseModel::userHasAllBranchAccess($request->user());
        if ($branchId && !$canManageAllBranches) {
            $this->syncBranchPrice($product, $request, $data['price'] ?? null, $branchId);
        }
        if (array_key_exists('branch_prices', $data)) {
            $this->syncBranchPrices($product, $request, $data['branch_prices'] ?? []);
        }
        if (array_key_exists('prices', $data)) {
            $this->syncProductPrices($product, $data['prices'] ?? []);
        }

        if (!empty($data['units']) && is_array($data['units'])) {
            // إعادة تنظيم الوحدات
            $organizedUnits = [];

            foreach ($data['units'] as $unitData) {
                $unitId = $unitData['unit_id'];

                if (!isset($organizedUnits[$unitId])) {
                    // أول مرة نشوف فيها الـ unit_id
                    $organizedUnits[$unitId] = [
                        'unit_id' => $unitId,
                        'cost_price' => $unitData['cost_price'],
                        'sell_price' => $unitData['sell_price'],
                        'barcode' => $unitData['barcode'] ?? null,
                        'colors' => []
                    ];
                }

                // إضافة الألوان
                if (!empty($unitData['colors'])) {
                    foreach ($unitData['colors'] as $colorData) {
                        $organizedUnits[$unitId]['colors'][] = $colorData;
                    }
                }
            }

            // إدخال الوحدات المنظمة
            foreach ($organizedUnits as $unitData) {
                $productUnit = $product->units()->create([
                    'unit_id'     => $unitData['unit_id'],
                    'cost_price'  => $unitData['cost_price'],
                    'sell_price'  => $unitData['sell_price'],
                    'barcode'     => $unitData['barcode'] ?? null,
                ]);

                if (!empty($unitData['colors'])) {
                    foreach ($unitData['colors'] as $colorData) {
                        $productUnit->colors()->create([
                            'color_id' => $colorData['color_id'],
                            'stock'    => $colorData['stock'],
                        ]);
                    }
                }
            }
        }
$warehouseIds = $data['warehouse_ids'] ?? [];
if (empty($warehouseIds) && $branchId) {
    $warehouseIds = $this->warehouseIdsForBranch($product, $branchId);
}
$this->linkWarehouses($product, $warehouseIds, $data['warehouse_stocks'] ?? []);
        if (request('image') !== null) {
            $this->crudRepository->AddMediaCollection('image', $product);
        }

        DB::commit();

        return new ProductResource($product->load(['units.colors', 'branchPrices', 'prices']));

    } catch (\Illuminate\Validation\ValidationException $e) {
        DB::rollBack();
        throw $e;
    } catch (Exception $e) {
        DB::rollBack();
        return JsonResponse::respondError($e->getMessage());
    }
}



    

public function update(ProductUpdateRequest $request, Product $product)
{
    DB::beginTransaction();

    try {
        $data = $request->validated();
        $branchId = $this->resolveProductBranchId($request, $data);
        $canManageAllBranches = \App\Models\BaseModel::userHasAllBranchAccess($request->user());

$updateData = collect($data)->except([
    'units', 'image', 'image_url', 'warehouse_ids', 'warehouse_stocks',
    'removed_warehouse_ids', 'branch_ids', 'branch_id', 'branch_prices', 'prices', 'price', 'stock',
])->filter(fn ($v, $k) => \Illuminate\Support\Facades\Schema::hasColumn('products', $k))
  ->toArray();
        // The all-branches admin price is the fallback for branches without an override.
        if ((!$branchId || $canManageAllBranches) && array_key_exists('price', $data) && $data['price'] !== null) {
            $updateData['price'] = round((float) $data['price'], 2);
        }

  $this->crudRepository->update(
    $updateData,
    $product->id
);
        if ($branchId && !$canManageAllBranches) {
            $this->syncBranchPrice($product, $request, $data['price'] ?? null, $branchId);
        }
        if (array_key_exists('branch_prices', $data)) {
            $this->syncBranchPrices($product, $request, $data['branch_prices'] ?? []);
        }
        if (array_key_exists('prices', $data)) {
            $this->syncProductPrices($product, $data['prices'] ?? []);
        }
        $removed = array_map('intval', $data['removed_warehouse_ids'] ?? []);
if ($removed) {
    ProductWarehouse::withoutGlobalScopes()
        ->where('product_id', $product->id)
        ->whereIn('warehouse_id', $removed)
        ->delete();
}

$warehouseIds = $data['warehouse_ids'] ?? [];
if (empty($warehouseIds) && $branchId) {
    $warehouseIds = $this->warehouseIdsForBranch($product, $branchId);
}
$this->linkWarehouses($product, $warehouseIds, $data['warehouse_stocks'] ?? []);

        if ($request->has('image') && $request->input('image') !== null) {
            $this->crudRepository->AddMediaCollection('image', $product);
        }

        if (!empty($data['units']) && is_array($data['units'])) {
            // تنظيم الوحدات وإزالة الألوان المكررة
            $organizedUnits = [];

            foreach ($data['units'] as $unitData) {
                $unitId = $unitData['unit_id'];

                if (!isset($organizedUnits[$unitId])) {
                    $organizedUnits[$unitId] = [
                        'unit_id' => $unitId,
                        'cost_price' => $unitData['cost_price'],
                        'sell_price' => $unitData['sell_price'],
                        'barcode' => $unitData['barcode'] ?? null,
                        'colors' => []
                    ];
                }

                // إزالة الألوان المكررة
                if (!empty($unitData['colors'])) {
                    foreach ($unitData['colors'] as $colorData) {
                        $colorExists = false;
                        foreach ($organizedUnits[$unitId]['colors'] as $existingColor) {
                            if ($existingColor['color_id'] == $colorData['color_id']) {
                                $colorExists = true;
                                break;
                            }
                        }

                        if (!$colorExists) {
                            $organizedUnits[$unitId]['colors'][] = $colorData;
                        }
                    }
                }
            }

            // الحصول على الـ unit_ids الموجودة حالياً
            $existingUnitIds = $product->units()->pluck('unit_id')->toArray();
            $newUnitIds = array_keys($organizedUnits);

            // حذف الوحدات التي لم تعد موجودة
            $unitsToDelete = array_diff($existingUnitIds, $newUnitIds);
            if (!empty($unitsToDelete)) {
                $product->units()->whereIn('unit_id', $unitsToDelete)->each(function ($unit) {
                    $unit->colors()->delete();
                    $unit->delete();
                });
            }

            // تحديث أو إضافة الوحدات الجديدة
            foreach ($organizedUnits as $unitId => $unitData) {
                // ✅ استخدام updateOrCreate بدلاً من create
                $productUnit = $product->units()->updateOrCreate(
                    ['unit_id' => $unitId],
                    [
                        'cost_price' => $unitData['cost_price'],
                        'sell_price' => $unitData['sell_price'],
                        'barcode' => $unitData['barcode'] ?? null,
                    ]
                );

                // حذف الألوان القديمة لهذه الوحدة
                $productUnit->colors()->delete();

                // إضافة الألوان الجديدة
                if (!empty($unitData['colors'])) {
                    foreach ($unitData['colors'] as $colorData) {
                        $productUnit->colors()->create([
                            'color_id' => $colorData['color_id'],
                            'stock'    => $colorData['stock'],
                        ]);
                    }
                }
            }
        } else {
            // إذا ما فيش units، احذف كل الحجات القديمة
            $product->units()->each(function ($unit) {
                $unit->colors()->delete();
                $unit->delete();
            });
        }

        DB::commit();

        return JsonResponse::respondSuccess(
            trans(JsonResponse::MSG_UPDATED_SUCCESSFULLY),
            new ProductResource($product->refresh()->load(['units.colors', 'branchPrices', 'prices']))
        );

    } catch (\Illuminate\Validation\ValidationException $e) {
        DB::rollBack();
        throw $e;
    } catch (\Exception $e) {
        DB::rollBack();
        return JsonResponse::respondError($e->getMessage());
    }
}


    public function destroy(Request $request): ?\Illuminate\Http\JsonResponse
    {
        try {
            $this->crudRepository->deleteRecords('products', $request['items']);
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_DELETED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }

    public function restore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $this->crudRepository->restoreItem(Product::class, $request['items']);
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_RESTORED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }




    public function forceDelete(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $this->crudRepository->deleteRecordsFinial(Product::class, $request['items']);
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_FORCE_DELETED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }


    public function searchByProductName(Request $request)
    {
        $request->validate([
            'name' => 'required|string'
        ]);

        try {
            $products = Product::with(['category'])
                ->where('name', 'LIKE', '%' . $request->query('name') . '%')
                ->get();

            if ($products->isEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => "لا توجد منتجات باسم {$request->query('name')}"
                ], 404);
            }

            return response()->json([
                'status'  => true,
                'message' => 'تم العثور على المنتجات',
                'data'    => $products
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'حدث خطأ أثناء البحث',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

  public function getProductsByBranch(Request $request)
{
    $data = $request->validate([
          'branch_id' => ['required', 'integer'],
        'category_id' => ['nullable', 'exists:categories,id'],
    ]);

    $branchId = (int) $data['branch_id'];
      $user = $request->user();
      $tenantId = $user?->tenant_id ?: (app()->bound('currentTenantId') ? app('currentTenantId') : null);

      abort_unless($user && $tenantId, 403, 'A tenant context is required.');
      if ($user instanceof Employee && !\App\Models\BaseModel::userHasAllBranchAccess($user)) {
          abort_unless((int) $user->branch_id > 0 && (int) $user->branch_id === $branchId, 403, 'You may only view your assigned branch catalog.');
      } elseif (!\App\Models\BaseModel::userHasAllBranchAccess($user) && !($user->super_admin ?? false) && $user->branch_id) {
          abort_unless((int) $user->branch_id === $branchId, 403, 'You may only view your assigned branch catalog.');
      }

      // Warehouses are branch-scoped by BaseModel. POS may only access its own
      // branch, but admins can select a branch explicitly; tenant ownership is
      // always applied explicitly when bypassing the branch scope.
      $branchQuery = DB::table('branches')
          ->join('warehouses', 'warehouses.branch_id', '=', 'branches.id')
          ->where('branches.id', $branchId)
          ->where('branches.active', true)
          ->whereNull('branches.deleted_at')
          ->where('warehouses.tenant_id', $tenantId)
          ->where('warehouses.branch_id', $branchId);
      $branchQuery->where('warehouses.active', true)->whereNull('warehouses.deleted_at');
      if (Schema::hasColumn('branches', 'tenant_id')) {
          $branchQuery->where('branches.tenant_id', $tenantId);
      }
      $branchIsAvailable = $branchQuery->exists();
      abort_unless($branchIsAvailable, 404, 'Branch not found.');

        $products = Product::query()
          ->withoutGlobalScope('branch')
          ->where('products.tenant_id', $tenantId)
          ->with([
              'category',
              'automotiveService',
              'branchPrices' => function ($query) use ($branchId) {
                  $query->where('branch_id', $branchId);
              },
              'units.colors',
              'prices',
              'warehouses' => function ($query) use ($branchId, $tenantId) {
                  $query->withoutGlobalScope('branch')
                      ->where('warehouses.tenant_id', $tenantId)
                      ->where('warehouses.branch_id', $branchId)
                      ->withPivot(['stock']);
              },
          ])

        // Regular products must be registered in this branch's warehouse.
        // Automotive services are tenant catalog entries and may not have a
        // product_warehouse row, so they must remain visible in POS as well.
        ->where(function ($query) use ($branchId, $tenantId) {
            $query->whereHas('warehouses', function ($warehouseQuery) use ($branchId, $tenantId) {
                $warehouseQuery->withoutGlobalScope('branch')
                    ->where('warehouses.tenant_id', $tenantId)
                    ->where('warehouses.branch_id', $branchId);
            })->orWhereHas('automotiveService', function ($serviceQuery) {
                $serviceQuery->where('active', true);
            });
        })

        // فلتر التصنيف لو موجود
        ->when(
            !empty($data['category_id']),
            function ($query) use ($data) {
                $query->where('category_id', $data['category_id']);
            }
        )

        ->distinct()
        ->get();

    // The POS must use stock for the selected branch, not the tenant-wide
    // product aggregate, so a pending transfer cannot make stock sellable.
    $products->each(function (Product $product) use ($branchId): void {
        $override = $product->branchPrices->firstWhere('branch_id', $branchId);
        $overridePrice = (float) ($override?->price ?? 0);
        $product->setAttribute('display_price', $overridePrice > 0 ? $overridePrice : (float) ($product->price ?? 0));
        if ($product->automotiveService?->item_type === 'service') {
            $product->setAttribute('stock', 999999);
            return;
        }
        $product->setAttribute('stock', (float) $product->warehouses->sum(fn ($warehouse) => (float) $warehouse->pivot->stock));
    });

    return ProductResource::collection($products);
}

    private function syncBranchPrice(Product $product, Request $request, mixed $price, ?int $branchId = null): void
    {
        if ($price === null) return;

        $branchId = (int) ($branchId
            ?: $request->user()?->branch_id
            ?: (app()->bound('currentBranchId') ? app('currentBranchId') : 0));
        $tenantId = (int) ($request->user()?->tenant_id
            ?: (app()->bound('currentTenantId') ? app('currentTenantId') : $product->tenant_id));
        if (!$branchId || !$tenantId) return;

        ProductBranchPrice::updateOrCreate(
            ['tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $product->id],
            ['price' => round((float) $price, 2)]
        );
    }

    private function syncBranchPrices(Product $product, Request $request, array $branchPrices): void
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id
            ?: (app()->bound('currentTenantId') ? app('currentTenantId') : $product->tenant_id));
        $canManageAllBranches = \App\Models\BaseModel::userHasAllBranchAccess($user);
        $allowedBranchId = (int) ($user?->branch_id
            ?: (app()->bound('currentBranchId') ? app('currentBranchId') : 0));

        foreach ($branchPrices as $branchPriceData) {
            $branchId = (int) ($branchPriceData['branch_id'] ?? 0);
            if (!$branchId) {
                continue;
            }

            if (!$canManageAllBranches && $allowedBranchId && $allowedBranchId !== $branchId) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'branch_prices' => 'You may only update prices for your assigned branch.',
                ]);
            }

            $branchExists = Branch::withoutGlobalScope('branch')
                ->where('tenant_id', $tenantId)
                ->whereKey($branchId)
                ->exists();
            if (!$tenantId || !$branchExists) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'branch_prices' => 'A selected branch does not belong to this tenant.',
                ]);
            }

            $price = round((float) $branchPriceData['price'], 2);
            $record = ProductBranchPrice::withoutGlobalScopes(['tenant', 'branch'])
                ->withTrashed()
                ->firstOrNew([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'product_id' => $product->id,
                ]);
            $record->tenant_id = $tenantId;
            $record->branch_id = $branchId;
            $record->product_id = $product->id;
            $record->price = $price;

            if ($record->exists && $record->trashed()) {
                $record->restore();
            } else {
                $record->save();
            }
        }
    }

    private function syncProductPrices(Product $product, array $prices): void
    {
        $product->prices()->delete();

        foreach ($prices as $price) {
            $product->prices()->create([
                'price_type' => $price['price_type'],
                'min_quantity' => $price['min_quantity'],
                'price' => $price['price'],
                'unit_id' => $price['unit_id'] ?? null,
                'color_id' => $price['color_id'] ?? null,
            ]);
        }
    }

    public function warehouseStock(Request $request)
    {
        $data = $request->validate([
            'filters.warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'filters.product_id_in' => ['nullable', 'array'],
            'filters.product_id_in.*' => ['integer'],
        ]);

        $filters = $data['filters'];
        $query = ProductWarehouse::query()
            ->where('warehouse_id', (int) $filters['warehouse_id']);

        if (!empty($filters['product_id_in'])) {
            $query->whereIn('product_id', $filters['product_id_in']);
        }

        return JsonResponse::respondSuccess('Success', $query->get(['product_id', 'warehouse_id', 'stock']));
    }



  public function getRevenueReport(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        $branch_id = $data['branch_id'] ?? null;

        $today = Carbon::today();
        $startOfMonth = Carbon::now()->startOfMonth();
        $threeMonthsAgo = Carbon::now()->subMonths(3)->startOfMonth();

        // =========================
        // Query الفواتير
        // =========================
        $itemsQuery = InvoiceItem::with([
            'invoice.branch',
            'product.category'
        ]);

        if ($branch_id) {
            $itemsQuery->whereHas('invoice', function ($q) use ($branch_id) {
                $q->where('branch_id', $branch_id);
            });
        }

        $items = $itemsQuery->get();

        // =========================
        // الإيرادات حسب الفترة
        // =========================
        $todayRevenue = $items->filter(function ($item) use ($today) {
            return $item->invoice &&
                $item->invoice->created_at >= $today;
        })->sum('total');

        $monthRevenue = $items->filter(function ($item) use ($startOfMonth) {
            return $item->invoice &&
                $item->invoice->created_at >= $startOfMonth;
        })->sum('total');

        $threeMonthsRevenue = $items->filter(function ($item) use ($threeMonthsAgo) {
            return $item->invoice &&
                $item->invoice->created_at >= $threeMonthsAgo;
        })->sum('total');

        // =========================
        // كل التصنيفات + الكميات
        // =========================
        $categorySales = $items
            ->filter(fn($item) => $item->product)
            ->groupBy(function ($item) {
                return optional($item->product)->category_id;
            })
            ->map(function ($group) {
                return $group->sum('quantity');
            });

        $topCategories = Category::query()
            ->select('id', 'name')
            ->get()
            ->map(function ($category) use ($categorySales) {
                return [
                    'category_id' => $category->id,
                    'category_name' => $category->name, // اسم التصنيف
                    'total_quantity' => $categorySales[$category->id] ?? 0
                ];
            })
            ->sortByDesc('total_quantity')
            ->whereNull('parent_id')
            ->take(5)
            ->values();

        // =========================
        // الإيرادات لكل فرع
        // =========================
        $branchRevenues = $items
            ->filter(fn($item) => $item->invoice)
            ->groupBy(function ($item) {
                return $item->invoice->branch_id;
            })
            ->map(function ($group) {
                $branch = optional($group->first()->invoice->branch);

                return [
                    'branch_id' => $branch->id ?? null,
                    'branch_name' => $branch->name ?? 'N/A',
                    'revenue' => $group->sum('total')
                ];
            })
            ->values();

        return response()->json([
            'today_revenue' => $todayRevenue,
            'month_revenue' => $monthRevenue,
            'three_months_revenue' => $threeMonthsRevenue,
            'top_categories' => $topCategories,
            'branch_revenues' => $branchRevenues
        ]);
    }

    public function importProducts(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv'
        ]);

        try {

            Excel::import(new ProductImport, $request->file('file'));

            return response()->json([
                'status' => true,
                'message' => 'The products were imported successfully.'
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => 'An error occurred during import',
                'error' => $e->getMessage()
            ], 500);
        }
    }




    public function addStock(Request $request)
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id'   => 'required|exists:products,id',
            'items.*.warehouse_id' => 'required|exists:warehouses,id',
            'items.*.unit_id'      => 'nullable|exists:units,id',
            'items.*.color_id'     => 'nullable|exists:colors,id',
            'items.*.stock'        => 'required|numeric|min:1',
            'items.*.cost'         => 'required|numeric|min:0',
        ]);

        DB::beginTransaction();

        try {

        foreach ($request->items as $item) {

            // 1️⃣ المنتج
            $product = Product::findOrFail($item['product_id']);
            $product->increment('stock', $item['stock']);
            $product->cost = $item['cost'];
            $product->beginning_balance = 1;
            $product->save();

            // 2️⃣ warehouse
            $productWarehouse = ProductWarehouse::firstOrCreate([
                'product_id'   => $item['product_id'],
                'warehouse_id' => $item['warehouse_id'],
            ]);

            $productWarehouse->increment('stock', $item['stock']);

            // ✅ استخدم data_get عشان لو مش موجود مايعملش error
            $unitId  = data_get($item, 'unit_id');
            $colorId = data_get($item, 'color_id');

            $productUnit = null;

            // 3️⃣ unit (اختياري)
            if ($unitId) {
                $productUnit = ProductUnit::firstOrCreate([
                    'product_id' => $item['product_id'],
                    'unit_id'    => $unitId,
                ]);
            }

            // 4️⃣ color (اختياري برضه)
            if ($productUnit && $colorId) {
                $unitColor = ProductUnitColor::firstOrCreate([
                    'product_unit_id' => $productUnit->id,
                    'color_id'        => $colorId,
                ]);

                $unitColor->increment('stock', $item['stock']);
            }
        }

            DB::commit();

            return response()->json([
                'message' => 'Stock added successfully'
            ]);

        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }



    public function updateStock(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'warehouse_id' => 'required|exists:warehouses,id',
            'unit_id' => 'nullable|exists:units,id',
            'color_id' => 'nullable|exists:colors,id',
            'stock' => 'required|numeric|min:0',
            'cost' => 'required|numeric|min:0',
            'old_warehouse_id' => 'nullable|exists:warehouses,id',
            'old_unit_id' => 'nullable|exists:units,id',
            'old_color_id' => 'nullable|exists:colors,id',
        ]);

        try {
            $result = DB::transaction(function () use ($request) {
                $productId = (int) $request->product_id;
                $newStock = (float) $request->stock;
                $targetWarehouseId = (int) $request->warehouse_id;
                $oldWarehouseId = (int) ($request->old_warehouse_id ?: $targetWarehouseId);
                $product = Product::query()->lockForUpdate()->findOrFail($productId);

                // This update must find legacy rows even when their tenant_id
                // was added after the row was created. The authenticated
                // tenant is already resolved by the route middleware.
                $oldWarehouse = ProductWarehouse::withoutGlobalScopes()
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $oldWarehouseId)
                    ->lockForUpdate()
                    ->first();
                $targetWarehouse = ProductWarehouse::withoutGlobalScopes()
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $targetWarehouseId)
                    ->lockForUpdate()
                    ->first();

                // The entered number is the final quantity, never an increment.
                if ($oldWarehouseId !== $targetWarehouseId && $oldWarehouse) {
                    $oldWarehouse->update(['stock' => 0]);
                }
                $targetWarehouse ??= ProductWarehouse::withoutGlobalScopes()->create([
                    'product_id' => $productId,
                    'warehouse_id' => $targetWarehouseId,
                    'stock' => 0,
                    'cost' => $request->cost,
                ]);
                $targetWarehouse->update([
                    'stock' => $newStock,
                    'cost' => $request->cost,
                ]);

                if ($request->filled('old_unit_id') && $request->filled('old_color_id')) {
                    $oldUnit = ProductUnit::where('product_id', $productId)
                        ->where('unit_id', $request->old_unit_id)->first();
                    if ($oldUnit) {
                        ProductUnitColor::where('product_unit_id', $oldUnit->id)
                            ->where('color_id', $request->old_color_id)
                            ->update(['stock' => 0]);
                    }
                }
                if ($request->filled('unit_id') && $request->filled('color_id')) {
                    $unit = ProductUnit::firstOrCreate([
                        'product_id' => $productId,
                        'unit_id' => $request->unit_id,
                    ]);
                    ProductUnitColor::updateOrCreate(
                        ['product_unit_id' => $unit->id, 'color_id' => $request->color_id],
                        ['stock' => $newStock]
                    );
                }

                $product->update([
                    'stock' => $newStock,
                    'cost' => $request->cost,
                    'beginning_balance' => true,
                ]);

                return ['stock' => $newStock, 'warehouse_id' => $targetWarehouseId];
            });

            return response()->json([
                'result' => 'Success',
                'message' => 'Opening balance updated to the exact quantity.',
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json(['result' => 'Error', 'message' => $e->getMessage()], 422);
        }
    }

    public function deleteOpeningBalance(Product $product): \Illuminate\Http\JsonResponse
    {
        try {
            DB::transaction(function () use ($product): void {
                $product->update([
                    'stock' => 0,
                    'beginning_balance' => false,
                ]);

                ProductWarehouse::withoutGlobalScopes()
                    ->where('product_id', $product->id)
                    ->update(['stock' => 0]);

                ProductUnitColor::whereHas('productUnit', function ($query) use ($product): void {
                    $query->where('product_id', $product->id);
                })->update(['stock' => 0]);
            });

            return response()->json([
                'result' => 'Success',
                'message' => 'Opening balance deleted successfully.',
            ]);
        } catch (Exception $e) {
            return response()->json([
                'result' => 'Error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

public function stockDetails(Request $request)
{
    $request->validate([
        'product_id'   => 'required|exists:products,id',
        'warehouse_id' => 'nullable|exists:warehouses,id',
    ]);

    try {
        $productId = (int) $request->product_id;
        $warehouseId = $request->filled('warehouse_id')
            ? (int) $request->warehouse_id
            : null;

        $product = Product::findOrFail($productId);

        // ✅ الـ ProductWarehouse
        if ($warehouseId) {
            $productWarehouse = ProductWarehouse::with(['warehouse.branch'])
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->first();
        } else {
            $productWarehouse = ProductWarehouse::with(['warehouse.branch'])
                ->where('product_id', $productId)
                ->where('stock', '>', 0)
                ->first();

            if (!$productWarehouse) {
                $productWarehouse = ProductWarehouse::with(['warehouse.branch'])
                    ->where('product_id', $productId)
                    ->first();
            }
        }

        // ✅ الـ ProductUnit + Color
        $productUnit = ProductUnit::where('product_id', $productId)->first();
        $productUnitColor = $productUnit
            ? ProductUnitColor::where('product_unit_id', $productUnit->id)->first()
            : null;

        // ✅ احسب الكميات
        $productStock = (float) $product->stock;
        $warehouseStock = (float) ($productWarehouse?->stock ?? 0);
        $unitColorStock = (float) ($productUnitColor?->stock ?? 0);

        // ✅ الكمية الصح: 
        // 1. لو فيه unit_color_stock > 0 → استخدمها
        // 2. لو مفيش → استخدم warehouse_stock
        // 3. لو مفيش → استخدم product_stock
        $displayStock = 0;
        if ($unitColorStock > 0) {
            $displayStock = $unitColorStock;
        } elseif ($warehouseStock > 0) {
            $displayStock = $warehouseStock;
        } else {
            $displayStock = $productStock;
        }

        // ✅ Fallback لو مفيش warehouse
        if (!$productWarehouse) {
            $fallbackWarehouse = \App\Models\Warehouse::where('tenant_id', $product->tenant_id)
                ->whereNull('deleted_at')
                ->orderByDesc('main_branch')
                ->orderBy('id')
                ->first();

            return response()->json([
                'result' => 'Success',
                'message' => 'Stock details fetched (no warehouse record yet)',
                'data' => [
                    'record_id'         => null,
                    'product_id'        => $product->id,
                    'warehouse_id'      => $fallbackWarehouse?->id,
                    'branch_id'         => $fallbackWarehouse?->branch_id,
                    'branch_name'       => $fallbackWarehouse?->branch?->name,
                    'branch_name_ar'    => $fallbackWarehouse?->branch?->name_ar,
                    'warehouse_name'    => $fallbackWarehouse?->name,
                    'warehouse_name_ar' => $fallbackWarehouse?->name_ar,
                    'unit_id'           => $productUnit?->unit_id,
                    'color_id'          => $productUnitColor?->color_id,

                    'product_stock'     => $productStock,
                    'warehouse_stock'   => 0,
                    'unit_color_stock'  => $unitColorStock,
                    'stock'             => $displayStock,

                    'cost'              => $product->cost,
                    'price'             => $product->price,
                    'warehouse'         => $fallbackWarehouse,
                ],
            ]);
        }

        return response()->json([
            'result' => 'Success',
            'message' => 'Stock details fetched successfully',
            'data' => [
                'record_id'         => $productWarehouse->id,
                'product_id'        => $productWarehouse->product_id,
                'warehouse_id'      => $productWarehouse->warehouse_id,
                'branch_id'         => $productWarehouse->warehouse?->branch_id,
                'branch_name'       => $productWarehouse->warehouse?->branch?->name,
                'branch_name_ar'    => $productWarehouse->warehouse?->branch?->name_ar,
                'warehouse_name'    => $productWarehouse->warehouse?->name,
                'warehouse_name_ar' => $productWarehouse->warehouse?->name_ar,
                'unit_id'           => $productUnit?->unit_id,
                'color_id'          => $productUnitColor?->color_id,

                'product_stock'     => $productStock,
                'warehouse_stock'   => $warehouseStock,
                'unit_color_stock'  => $unitColorStock,
                'stock'             => $displayStock,  // ✅ الكمية الصح

                'cost'              => $productWarehouse->cost ?? $product->cost,
                'price'             => $product->price,
                'warehouse'         => $productWarehouse->warehouse,
            ],
        ]);
    } catch (Exception $e) {
        return response()->json([
            'result' => 'Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}

public function productWarehouses(Request $request)
{
    $request->validate([
        'product_id' => 'required|exists:products,id',
    ]);

    try {
        $productId = (int) $request->product_id;
        $product = Product::findOrFail($productId);

        // ✅ كل مخازن الـ tenant مع الـ branch
        $tenantWarehouses = \App\Models\Warehouse::where('tenant_id', $product->tenant_id)
            ->whereNull('deleted_at')
            ->with('branch')
            ->orderByDesc('main_branch')
            ->orderBy('id')
            ->get();

        // ✅ الـ ProductWarehouse مرتبطة بالمنتج
        $productWarehouseMap = ProductWarehouse::where('product_id', $productId)
            ->get()
            ->keyBy('warehouse_id');

        $data = $tenantWarehouses->map(function ($w) use ($productWarehouseMap) {
            $pw = $productWarehouseMap->get($w->id);

            return [
                'record_id'         => $pw?->id,
                'warehouse_id'      => $w->id,
                'warehouse_name'    => $w->name,
                'warehouse_name_ar' => $w->name_ar,
                'branch_id'         => $w->branch_id,              // ✅
                'branch_name'       => $w->branch?->name,          // ✅
                'branch_name_ar'    => $w->branch?->name_ar,       // ✅
                'stock'             => (float) ($pw?->stock ?? 0),
                'cost'              => (float) ($pw?->cost ?? 0),
                'has_stock'         => $pw !== null && (float) $pw->stock > 0,
            ];
        });

        return response()->json([
            'result' => 'Success',
            'data' => $data,
        ]);
    } catch (Exception $e) {
        return response()->json([
            'result' => 'Error',
            'message' => $e->getMessage(),
        ], 500);
    }
}
private function resolveProductBranchId(Request $request, array $data): ?int
{
    $branchId = $data['branch_id']
        ?? (($data['branch_ids'] ?? []) ? reset($data['branch_ids']) : null)
        ?? $request->user()?->branch_id
        ?? (app()->bound('currentBranchId') ? app('currentBranchId') : null);

    if (!$branchId) {
        return null;
    }

    $branchId = (int) $branchId;
    $user = $request->user();
    if ($user && !\App\Models\BaseModel::userHasAllBranchAccess($user) && $user->branch_id
        && (int) $user->branch_id !== $branchId) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'branch_id' => 'You may only use your assigned branch.',
        ]);
    }

    return $branchId;
}

private function warehouseIdsForBranch(Product $product, int $branchId): array
{
    $tenantId = (int) ($product->tenant_id
        ?: request()->user()?->tenant_id
        ?: (app()->bound('currentTenantId') ? app('currentTenantId') : 0));

    $query = \App\Models\Warehouse::withoutGlobalScopes()
        ->where('tenant_id', $tenantId)
        ->where('branch_id', $branchId)
        ->whereNull('deleted_at');

    if (Schema::hasColumn('warehouses', 'active')) {
        $query->where('active', true);
    }

    $warehouseId = $query->orderByDesc('main_branch')->orderBy('id')->value('id');
    if (!$warehouseId) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'branch_id' => 'No active warehouse is configured for the selected branch.',
        ]);
    }

    return [(int) $warehouseId];
}

private function linkWarehouses(Product $product, ?array $warehouseIds, array $warehouseStocks = []): void
{
    $tenantId = $product->tenant_id;

    if (empty($warehouseIds)) {
        // Keep current links, including legacy rows hidden by the pivot's
        // tenant scope, so they can be reconciled below instead of duplicated.
        $existingWarehouseIds = ProductWarehouse::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // Ignore any corrupt cross-tenant links; never adopt them.
        $warehouseIds = empty($existingWarehouseIds) ? [] :
            \App\Models\Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $existingWarehouseIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        if (empty($warehouseIds)) {
            // ✅ اختار المخزن الرئيسي لنفس الـ tenant فقط
            $main = \App\Models\Warehouse::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderByDesc('main_branch')
            ->orderBy('id')
            ->first();

            $warehouseIds = $main ? [$main->id] : [];
        }
    }

    if (empty($warehouseIds)) {
        \Log::warning("No warehouse found for product {$product->id} (tenant {$tenantId})");
        return;
    }

    // A stale/null tenant_id can hide an existing pivot row from Eloquent's
    // global scope, although the database unique key still sees that row.
    // Validate every warehouse against the product tenant before bypassing it.
    $warehouseIds = array_values(array_unique(array_map('intval', $warehouseIds)));
    $ownedWarehouseIds = \App\Models\Warehouse::withoutGlobalScopes()
        ->where('tenant_id', $tenantId)
        ->whereIn('id', $warehouseIds)
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();

    if (count($ownedWarehouseIds) !== count($warehouseIds)) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'warehouse_ids' => 'One or more selected warehouses do not belong to this tenant.',
        ]);
    }

    $fallbackStock = (float) ($product->stock ?? 0);
    foreach ($ownedWarehouseIds as $warehouseId) {
        $pivot = ProductWarehouse::withoutGlobalScopes()->firstOrNew([
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
        ]);

        // Repair ownership only after verifying both related records belong
        // to this tenant, and never overwrite stock/cost on an existing row.
        $hasExplicitStock = array_key_exists((string) $warehouseId, $warehouseStocks) || array_key_exists($warehouseId, $warehouseStocks);
        $requestedStock = $warehouseStocks[$warehouseId] ?? $warehouseStocks[(string) $warehouseId] ?? null;
        $stock = $hasExplicitStock ? (float) $requestedStock : ($pivot->exists ? (float) $pivot->stock : (count($ownedWarehouseIds) === 1 ? $fallbackStock : 0));
        $pivot->forceFill([
            'tenant_id' => $tenantId,
            'stock' => $stock,
            'cost' => $pivot->exists ? $pivot->cost : ($product->cost ?? 0),
        ])->save();
    }
    $product->forceFill([
        'stock' => (float) ProductWarehouse::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('tenant_id', $tenantId)
            ->sum('stock'),
    ])->saveQuietly();
}

}
