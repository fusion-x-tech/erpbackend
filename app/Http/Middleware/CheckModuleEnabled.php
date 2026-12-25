<?php

namespace App\Http\Middleware;

use App\Models\TenantModule;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckModuleEnabled
{
    public function handle(Request $request, Closure $next, ?string $module = null): Response
    {
        $path = trim($request->path(), '/');
        if (in_array($path, [
            'api/customer-portal/login',
            'api/technician-portal/login',
            'api/sales-representative/login',
            'customer-portal/login',
            'technician-portal/login',
            'sales-representative/login',
        ], true)) {
            return $next($request);
        }
        $module ??= $this->moduleForPath($request->path());
        if (!$module) {
            return $next($request);
        }

        $user = $request->user() ?: auth('sanctum')->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        if ((bool) ($user->super_admin ?? false)) {
            return $next($request);
        }
        if (!$user->tenant_id) {
            return response()->json(['message' => 'Tenant is not configured.'], 403);
        }
        $activity = Tenant::withoutGlobalScopes()->whereKey($user->tenant_id)->value('business_type') ?? 'general';
        if (in_array($module, ['manufacturing', 'manufacturing_setup'], true) && $activity !== 'manufacturing') {
            return response()->json(['message' => 'This module is not available for your business activity.'], 403);
        }
        if ($module === 'projects' && $activity !== 'contracting') {
            return response()->json(['message' => 'This module is not available for your business activity.'], 403);
        }
        if ($module === 'agri_investment' && $activity !== 'agri_investment') {
            return response()->json(['message' => 'This module is not available for your business activity.'], 403);
        }
        $enabled = TenantModule::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('module_key', $module)
            ->value('is_enabled');
        // The module UI and enabled-modules endpoint treat a missing row as
        // enabled for backward compatibility with older tenants.
        if ($enabled !== null && !(bool) $enabled) {
            return response()->json(['message' => 'This module is disabled for your tenant.'], 403);
        }
        return $next($request);
    }

    private function moduleForPath(string $path): ?string
    {
        $path = preg_replace('#^api/#', '', trim($path, '/')) ?? trim($path, '/');
        $modules = [
            'crm' => ['crm', 'customer', 'customers'],
            'email' => [],
            'whatsapp' => ['whatsapp'],
            'google_calendar' => ['calendar', 'google-integrations'],
            'tasks' => ['tasks'],
            'manufacturing_setup' => ['manufacturing/setup'],
            'manufacturing' => ['manufacturing'],
            'inventory' => ['inventory', 'inventor', 'warehouse', 'warehouses', 'product', 'products', 'category', 'color', 'unit', 'offer'],
            'sales' => ['pos', 'sales', 'invoice', 'invoices', 'sales-invoice', 'sales-invoices', 'sales-return', 'return-invoice', 'sales-representative', 'delevery-man'],
            'purchasing' => ['supplier', 'suppliers', 'purchase', 'purchases', 'purchase-return', 'purchase-returns'],
            'finance' => ['finance', 'bank', 'bank-movement', 'revenue', 'currency', 'tax', 'treasury', 'treasury-movement', 'accounts', 'journal'],
            'hr' => ['employee', 'employees', 'attendance'],
            'reports' => ['reports'],
            'employee_financial_reports' => ['employee-financial-reports'],
            'warehouse_reports' => ['warehouse-reports'],
            'projects' => ['projects'],
            'workflow' => ['workflow'],
            'industries' => ['industries'],
            'product_ledger' => ['product-ledger'],
            'inventory_transfer_requests' => ['inventory-transfer-requests'],
            'representative' => ['representative'],
            'settings' => ['settings'],
            'access_control' => ['access-control'],
            'ai_assistant' => ['ai'],
            'automotive_service' => ['automotive', 'automotive-service', 'vehicles', 'service-orders', 'customer-portal', 'technician-portal'],
        ];

        foreach ($modules as $module => $prefixes) {
            foreach ($prefixes as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    return $module;
                }
            }
        }

        return null;
    }
}
