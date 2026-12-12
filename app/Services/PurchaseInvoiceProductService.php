<?php

namespace App\Services;

use App\Exceptions\PurchaseInvoiceWorkflowException;
use App\Models\Product;
use App\Models\Category;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PurchaseInvoiceProductService
{
    /** @return array{product: Product, unit_id: ?int, created: bool} */
    public function resolve(array $line, int $supplierId, PurchaseInvoice $invoice): array
    {
        $approved = $line['new_product'] ?? [];
        $product = null;

        if (!empty($line['product_id'])) {
            $product = Product::query()->withoutGlobalScope('branch')->find((int) $line['product_id']);
            if (!$product) {
                $this->fail('المنتج المحدد غير موجود في شركة المستخدم الحالية.', 'The selected product is not available in the current company.');
            }
        } else {
            $product = $this->findExisting(array_merge($line, $approved));
        }

        $created = false;
        $unitId = $this->resolveUnitId(
            $approved['unit_id'] ?? $line['unit_id'] ?? null,
            $approved['unit'] ?? $line['unit_label'] ?? null,
        );

        if ($product && $unitId === null && $product->units()->count() > 1) {
            $this->fail('المنتج له أكثر من وحدة ولم تُحدد وحدة بند الفاتورة. راجع الوحدة قبل الحفظ.', 'This product has multiple units but the invoice line has no selected unit. Review the unit before saving.');
        }

        if (!$product) {
            if (empty($approved['approved']) || empty(trim((string) ($approved['name'] ?? '')))) {
                $this->fail('يجب مراجعة اسم المنتج الجديد والموافقة عليه قبل حفظ الفاتورة.', 'Review and approve the new product name before saving the invoice.');
            }

            $product = $this->createProduct($approved, $unitId, $invoice);
            $created = true;
        } elseif ($unitId && !$product->units()->where('unit_id', $unitId)->exists()) {
            // An incoming unit is not silently attached to an existing product.
            // The reviewer must either select an existing unit or keep it empty.
            if (!empty($approved['approved']) && !empty($approved['create_unit'])) {
                $product->units()->create([
                    'unit_id' => $unitId,
                    'cost_price' => (float) ($line['price'] ?? 0),
                    'sell_price' => (float) ($approved['sale_price'] ?? 0),
                    'barcode' => $approved['barcode'] ?? null,
                ]);
            } else {
                $this->fail('وحدة الصنف لا تطابق وحدات المنتج الحالي. راجع اختيار الوحدة أو وافق على إضافتها.', 'The invoice unit is not configured for this product. Review the unit or approve adding it.');
            }
        }

        $supplier = Supplier::query()->find($supplierId);
        if (!$supplier || (int) $supplier->tenant_id !== (int) $product->tenant_id) {
            $this->fail('المورد المحدد غير موجود ضمن شركة المستخدم الحالية.', 'The selected supplier is not available in the current company.');
        }

        DB::table('product_supplier')->insertOrIgnore([
            // The request has already created the invoice inside the same transaction;
            // reject a cross-tenant supplier before attaching catalog data.
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'supplier_id' => $supplierId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['product' => $product, 'unit_id' => $unitId, 'created' => $created];
    }

    public function findExisting(array $identity): ?Product
    {
        $barcode = trim((string) ($identity['barcode'] ?? ''));
        if ($barcode !== '') {
            $product = Product::query()->withoutGlobalScope('branch')
                ->where('barcode', $barcode)->first();
            if ($product) return $product;

            $productUnit = DB::table('product_units as pu')
                ->join('products as p', 'p.id', '=', 'pu.product_id')
                ->where('pu.barcode', $barcode)
                ->whereNull('p.deleted_at')
                ->whereNull('pu.deleted_at')
                ->when($this->tenantId(), fn ($query, $tenantId) => $query->where('p.tenant_id', $tenantId))
                ->select('p.id')->first();
            if ($productUnit) return Product::query()->withoutGlobalScope('branch')->find($productUnit->id);
        }

        $sku = trim((string) ($identity['sku'] ?? ''));
        if ($sku !== '') {
            $product = Product::query()->withoutGlobalScope('branch')->where('sku', $sku)->first();
            if ($product) return $product;
        }

        $name = $this->normalize((string) ($identity['name'] ?? ''));
        if ($name === '') return null;

        $unitId = $this->resolveUnitId($identity['unit_id'] ?? null, $identity['unit'] ?? null);
        $identityName = mb_strtolower(trim((string) ($identity['name'] ?? '')));
        $candidates = Product::query()->withoutGlobalScope('branch')
            ->with(['units.unit'])
            ->where(function ($query) use ($identityName): void {
                $query->whereRaw('LOWER(TRIM(name)) = ?', [$identityName]);
                if ($this->hasArabicNameColumn()) {
                    $query->orWhereRaw('LOWER(TRIM(name_ar)) = ?', [$identityName]);
                }
            })
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->normalize((string) $candidate->name) !== $name
                && $this->normalize((string) $candidate->name_ar) !== $name) {
                continue;
            }

            if ($unitId !== null && $candidate->units->contains(fn ($unit) => (int) $unit->unit_id === $unitId)) {
                return $candidate;
            }

            if ($unitId === null && empty($identity['unit']) && $candidate->units->isEmpty()) {
                return $candidate;
            }

            $unitLabel = $this->normalize((string) ($identity['unit'] ?? ''));
            if ($unitLabel !== '' && $candidate->units->contains(function ($productUnit) use ($unitLabel): bool {
                $unit = $productUnit->unit;
                return $unit && in_array($unitLabel, [
                    $this->normalize((string) $unit->name),
                    $this->normalize((string) $unit->name_ar),
                    $this->normalize((string) $unit->code),
                ], true);
            })) {
                return $candidate;
            }

            if ($unitLabel !== '' && in_array($unitLabel, [
                $this->normalize((string) $candidate->stock_unit),
                $this->normalize((string) $candidate->base_unit),
            ], true)) {
                return $candidate;
            }
        }

        return null;
    }

    private function createProduct(array $data, ?int $unitId, PurchaseInvoice $invoice): Product
    {
        $categoryId = $data['category_id'] ?? null;
        if ($categoryId && !Category::query()->whereKey((int) $categoryId)->exists()) {
            $this->fail('التصنيف المحدد غير موجود ضمن شركة المستخدم الحالية.', 'The selected category is not available in the current company.');
        }
        $sku = trim((string) ($data['sku'] ?? '')) ?: $this->generateSku();
        $product = Product::query()->create([
            'name' => trim((string) $data['name']),
            'description' => $data['description'] ?? null,
            'sku' => $sku,
            'barcode' => trim((string) ($data['barcode'] ?? '')) ?: null,
            'category_id' => $categoryId,
            'stock' => 0,
            'cost' => 0,
            'price' => (float) ($data['sale_price'] ?? 0),
            'active' => true,
            'product_type' => 'good',
            'stock_unit' => $unitId ? Unit::query()->whereKey($unitId)->value('code') : ($data['unit'] ?? null),
            'base_unit' => $unitId ? Unit::query()->whereKey($unitId)->value('code') : ($data['unit'] ?? null),
            'auto_created' => true,
            'created_from_purchase_invoice_id' => $invoice->id,
        ]);

        if ($unitId) {
            $product->units()->create([
                'unit_id' => $unitId,
                'cost_price' => 0,
                'sell_price' => (float) ($data['sale_price'] ?? 0),
                'barcode' => trim((string) ($data['barcode'] ?? '')) ?: null,
            ]);
        }

        return $product;
    }

    private function resolveUnitId(mixed $unitId, mixed $unitLabel): ?int
    {
        if (is_numeric($unitId) && (int) $unitId > 0) {
            return Unit::query()->whereKey((int) $unitId)->value('id');
        }

        $label = $this->normalize((string) $unitLabel);
        if ($label === '') return null;

        $units = Unit::query()->get(['id', 'name', 'name_ar', 'code']);
        foreach ($units as $unit) {
            if (in_array($label, [
                $this->normalize((string) $unit->name),
                $this->normalize((string) $unit->name_ar),
                $this->normalize((string) $unit->code),
            ], true)) {
                return (int) $unit->id;
            }
        }
        return null;
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي']);
        return preg_replace('/[\p{Z}\s\p{P}\p{S}]+/u', '', $value) ?? $value;
    }

    private function hasArabicNameColumn(): bool
    {
        static $hasArabicNameColumn = null;
        return $hasArabicNameColumn ??= Schema::hasColumn('products', 'name_ar');
    }

    private function tenantId(): ?int
    {
        $user = auth()->user();
        $tenantId = $user?->tenant_id ?: (app()->bound('currentTenantId') ? (int) app('currentTenantId') : null);
        return $tenantId ? (int) $tenantId : null;
    }

    private function generateSku(): string
    {
        do {
            $sku = 'AUTO-' . strtoupper(Str::random(8));
            $exists = Product::query()->where('sku', $sku)->exists();
        } while ($exists);
        return $sku;
    }

    private function fail(string $messageAr, string $messageEn): never
    {
        throw new PurchaseInvoiceWorkflowException($messageAr, $messageEn);
    }
}
