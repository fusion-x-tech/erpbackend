<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantModule;
use Illuminate\Support\Collection;

/** مصدر واحد لسؤال: إيه الموديلات والصلاحيات اللي الشركة دي شايفاها فعلا؟ */
class TenantModuleAccess
{
    /** موديلات مرتبطة بنوع نشاط واحد */
    private const ACTIVITY_ONLY = [
        'manufacturing' => 'manufacturing',
        'manufacturing_setup' => 'manufacturing',
        'recipe_production' => 'manufacturing',
        'projects' => 'contracting',
        'agri_investment' => 'agri_investment',
    ];

    /** نفس القائمة المتاحة لشركات الاستثمار الزراعي في الواجهة */
    private const AGRI_VISIBLE = [
        'agri_investment', 'dashboard', 'crm', 'purchasing', 'finance', 'hr', 'reports', 'settings', 'inventory',
    ];

    /** بداية مفتاح الصلاحية => الموديلات اللي تظهرها. الأطول يكسب، ومصفوفة فاضية = تظهر دايما */
    private const PERMISSION_MODULES = [
        'sales.pos_return.' => ['pos'],
        'sales.pos_discount.' => ['pos'],
        'inventory.transfer_requests.' => ['inventory_transfer_requests'],
        'bank.' => ['finance'],
        'currency.' => ['finance'],
        'tax.' => ['finance'],
        'treasury.' => ['finance'],
        'automotive.' => ['automotive_service'],
        'branches.' => ['inventory'],
        'purchases-invoices.' => ['purchasing'],
        'sales_representative_reports.' => ['sales'],
        'users.' => ['settings'],
        'integrations.' => ['google_calendar', 'google_drive', 'email', 'whatsapp'],
        'notifications.' => [],
        'all_branch' => [],
    ];

    /** @return Collection<int, string> */
    public static function enabled(?Tenant $tenant, array $modules): Collection
    {
        $business = $tenant?->business_type ?? 'general';
        $configured = $tenant
            ? TenantModule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('deleted_at')->pluck('is_enabled', 'module_key')
            : collect();

        return collect($modules)->filter(function (string $key) use ($configured, $business): bool {
            if (isset(self::ACTIVITY_ONLY[$key]) && self::ACTIVITY_ONLY[$key] !== $business) return false;
            // A missing row counts as enabled, for tenants older than the module.
            return !$configured->has($key) || (bool) $configured[$key];
        })->values();
    }

    /** يرجع دالة: هل الصلاحية دي تخص حاجة ظاهرة للشركة؟ */
    public static function permissionFilter(Tenant $tenant): \Closure
    {
        $all = array_unique(array_merge(
            TenantModule::available(),
            ['employee_financial_reports', 'warehouse_reports', 'inventory_transfer_requests', 'representative'],
        ));
        $visible = self::enabled($tenant, $all);
        if ($tenant->business_type === 'agri_investment') {
            $visible = $visible->intersect(self::AGRI_VISIBLE);
        }
        $visible = $visible->flip();

        return function (string $permission) use ($visible, $all): bool {
            foreach (self::PERMISSION_MODULES as $prefix => $modules) {
                if (str_starts_with($permission, $prefix)) {
                    return $modules === [] || collect($modules)->contains(fn ($m) => $visible->has($m));
                }
            }
            $module = self::moduleOf($permission);
            // Keys that belong to no known module are left visible rather than silently hidden.
            return !in_array($module, $all, true) || $visible->has($module);
        };
    }

    public static function moduleOf(string $permission): string
    {
        return str_contains($permission, '.') ? strstr($permission, '.', true) : 'general';
    }
}
