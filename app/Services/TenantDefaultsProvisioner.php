<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Size;
use App\Models\Supplier;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

class TenantDefaultsProvisioner
{
    public const DEFAULT_CURRENCY_CODE = 'EGP';
    public const DEFAULT_CURRENCY_SYMBOL = 'م.ج';
    public const DEFAULT_TAX_RATE = 0;
    public const DEFAULT_TREASURY_BALANCE = 1_000_000;
    public const DEFAULT_PRODUCT_STOCK = 10;

    /**
     * Create the standard workspace records once, inside the caller's signup transaction.
     *
     * @return array<string, mixed>
     */
    public function provision(Tenant $tenant): array
    {
        return DB::transaction(function () use ($tenant): array {
            $tenantId = (int) $tenant->getKey();

            $branch = Branch::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'MAIN'],
                ['name' => 'الفرع الرئيسي', 'active' => true, 'main_branch' => true],
            );

            $warehouse = Warehouse::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'MAIN'],
                [
                    'branch_id' => $branch->id,
                    'name' => 'المخزن الرئيسي',
                    'active' => true,
                    'main_branch' => true,
                    'note' => 'تم إنشاء المخزن الرئيسي تلقائيا عند إنشاء مساحة العمل.',
                ],
            );

            $currency = Currency::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => self::DEFAULT_CURRENCY_CODE],
                [
                    'name' => 'جنيه مصري',
                    'symbol' => self::DEFAULT_CURRENCY_SYMBOL,
                    'exchange_rate' => '1',
                    'active' => true,
                    'default' => true,
                ],
            );
            Currency::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', '<>', $currency->id)
                ->update(['default' => false]);
            if (!$currency->default) {
                $currency->forceFill(['default' => true, 'active' => true])->save();
            }

            $tax = Tax::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => 'ضريبة صفرية'],
                ['rate' => (string) self::DEFAULT_TAX_RATE, 'active' => true, 'default' => true],
            );
            Tax::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', '<>', $tax->id)
                ->update(['default' => false]);
            if ((float) $tax->rate !== self::DEFAULT_TAX_RATE || !$tax->default) {
                $tax->forceFill(['rate' => (string) self::DEFAULT_TAX_RATE, 'default' => true, 'active' => true])->save();
            }

            $treasury = Treasury::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'MAIN-TREASURY-' . $tenantId],
                [
                    'branch_id' => $branch->id,
                    'name' => 'الخزينة الرئيسية',
                    'balance' => self::DEFAULT_TREASURY_BALANCE,
                    'currency' => self::DEFAULT_CURRENCY_CODE,
                    'is_main' => true,
                    'currencies' => [[
                        'currency_id' => $currency->id,
                        'balance' => self::DEFAULT_TREASURY_BALANCE,
                        'is_main' => true,
                    ]],
                    'notes' => 'رصيد افتتاحي افتراضي عند إنشاء مساحة العمل: 1,000,000 جنيه مصري.',
                ],
            );
            app(AccountLedgerService::class)->initializeTreasuryAccount($treasury);

            $category = Category::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => 'عام'],
                ['parent_id' => null, 'icon' => null],
            );

            $color = Color::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'DEFAULT'],
                ['name' => 'افتراضي', 'hex_code' => '#FFFFFF'],
            );

            $size = Size::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'FREE'],
                [
                    'name' => 'مقاس افتراضي',
                    'description' => 'مقاس افتراضي عام',
                    'sort_order' => 0,
                    'is_active' => true,
                ],
            );

            $units = [];
            foreach ([
                ['code' => 'PCS', 'name' => 'قطعة', 'type_unit' => 'count'],
                ['code' => 'KG', 'name' => 'كيلو جرام', 'type_unit' => 'weight'],
                ['code' => 'BOX', 'name' => 'عبوة', 'type_unit' => 'package'],
            ] as $unitData) {
                $units[$unitData['code']] = Unit::withoutGlobalScopes()->firstOrCreate(
                    ['tenant_id' => $tenantId, 'code' => $unitData['code']],
                    [
                        'name' => $unitData['name'],
                        'type_unit' => $unitData['type_unit'],
                        'position' => 'single',
                    ],
                );
            }
            $unit = $units['PCS'];

            $customer = Customer::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'is_default' => true],
                [
                    'branch_id' => $branch->id,
                    'name' => 'عميل افتراضي',
                    'active' => true,
                    'point' => 0,
                ],
            );
            $supplier = Supplier::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => 'مورد افتراضي'],
                [
                    'branch_id' => $branch->id,
                    'active' => true,
                    'note' => 'مورد افتراضي تم إنشاؤه تلقائيا عند إنشاء مساحة العمل.',
                ],
            );

            $product = Product::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'sku' => 'DEFAULT'],
                [
                    'name' => 'المنتج الأساسي',
                    'description' => 'منتج افتراضي تم إنشاؤه تلقائيا عند إنشاء مساحة العمل.',
                    'barcode' => null,
                    'price' => 0,
                    'cost' => 0,
                    'stock' => self::DEFAULT_PRODUCT_STOCK,
                    'reorder_level' => 0,
                    'category_id' => $category->id,
                    'beginning_balance' => false,
                    'active' => true,
                    'product_type' => 'good',
                    'stock_unit' => 'pcs',
                    'base_unit' => 'pcs',
                    'conversion_factor' => 1,
                    'tracking' => 'none',
                    'package_size' => 1,
                    'package_unit' => 'pcs',
                    'package_cost' => 0,
                ],
            );

            ProductUnit::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'product_id' => $product->id, 'unit_id' => $unit->id],
                ['cost_price' => 0, 'sell_price' => 0],
            );

            // Insert initial stock only once; repeated provisioning never resets inventory.
            DB::table('product_warehouse')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'stock' => self::DEFAULT_PRODUCT_STOCK,
                'cost' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return compact(
                'branch', 'warehouse', 'currency', 'tax', 'treasury',
                'category', 'color', 'size', 'units', 'customer', 'supplier', 'product',
            );
        });
    }
}
