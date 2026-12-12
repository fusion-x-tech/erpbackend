<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Currency;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\Treasury;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

class TenantDefaultsProvisioner
{
    public const DEFAULT_CURRENCY_CODE = 'EGP';
    public const DEFAULT_CURRENCY_SYMBOL = 'م.ج';
    public const DEFAULT_TAX_RATE = 0;
    public const DEFAULT_TREASURY_BALANCE = 1_000_000;

    /**
     * Create the standard workspace records once, inside the caller's signup transaction.
     *
     * @return array{branch: Branch, warehouse: Warehouse, currency: Currency, tax: Tax, treasury: Treasury}
     */
    public function provision(Tenant $tenant): array
    {
        return DB::transaction(function () use ($tenant): array {
            $tenantId = (int) $tenant->getKey();

            $branch = Branch::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'MAIN'],
                [
                    'name' => 'الفرع الرئيسي',
                    'active' => true,
                    'main_branch' => true,
                ],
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

            // Keep the tenant's configured EGP record as the sole default currency.
            Currency::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', '<>', $currency->id)
                ->update(['default' => false]);
            if (!$currency->default) {
                $currency->forceFill(['default' => true, 'active' => true])->save();
            }

            $tax = Tax::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => 'ضريبة صفرية'],
                [
                    'rate' => (string) self::DEFAULT_TAX_RATE,
                    'active' => true,
                    'default' => true,
                ],
            );
            Tax::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', '<>', $tax->id)
                ->update(['default' => false]);
            if ((float) $tax->rate !== self::DEFAULT_TAX_RATE || !$tax->default) {
                $tax->forceFill(['rate' => (string) self::DEFAULT_TAX_RATE, 'default' => true, 'active' => true])->save();
            }

            $balance = self::DEFAULT_TREASURY_BALANCE;
            $treasury = Treasury::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'MAIN-TREASURY-' . $tenantId],
                [
                    'branch_id' => $branch->id,
                    'name' => 'الخزينة الرئيسية',
                    'balance' => $balance,
                    'currency' => self::DEFAULT_CURRENCY_CODE,
                    'is_main' => true,
                    'currencies' => [[
                        'currency_id' => $currency->id,
                        'balance' => $balance,
                        'is_main' => true,
                    ]],
                    'notes' => 'رصيد افتتاحي افتراضي عند إنشاء مساحة العمل: 1,000,000 جنيه مصري.',
                ],
            );

            app(AccountLedgerService::class)->initializeTreasuryAccount($treasury);

            return compact('branch', 'warehouse', 'currency', 'tax', 'treasury');
        });
    }
}
