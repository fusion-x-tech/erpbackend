<?php

namespace App\Http\Middleware;

use App\Models\Permission;
use App\Models\Admin;
use App\Models\AutomotiveCustomerAccount;
use App\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceRoutePermission
{
    private const AGRI_REFERENCE_LISTS = [
        'customer/index', 'sales-representative/index', 'branch/index', 'treasury/index', 'currency/index', 'product/index',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?: auth('sanctum')->user();
        // Admin accounts are the tenant owners. AdminResource exposes role=admin,
        // but the role relation may not be loaded (or may be null) on the token user.
        $role = $user?->getAttribute('role');
        $roleName = is_object($role) ? (string) ($role->name ?? '') : (string) ($role ?? '');
        $isAdmin = $user instanceof Admin
            || str_contains(strtolower(trim($roleName)), 'admin');
        // A user may have only direct permissions and no role. Do not bypass
        // authorization in that case; hasPermission() checks both sources.
        if (!$user || $user instanceof AutomotiveCustomerAccount || (bool) ($user->super_admin ?? false) || $isAdmin) {
            return $next($request);
        }
        if ($user instanceof Employee && str_starts_with(trim($request->path(), '/'), 'api/technician-portal/') && $user->hasPermission('automotive.portal.technician_login')) {
            return $next($request);
        }

        $permission = $this->permissionFor($request);
        if (!$permission) {
            return $next($request);
        }

        $identifier = Permission::identifierColumn();
        $candidatePermissions = [$permission];
        // شاشة العقود الزراعية محتاجة تقرا القوائم دي بس (عملاء، مناديب، خزن...)
        if (in_array(preg_replace('#^api/#', '', trim($request->path(), '/')), self::AGRI_REFERENCE_LISTS, true)) {
            $candidatePermissions[] = 'agri_investment.view';
        }
        // POS and purchasing need read-only reference data. Do not grant
        // sales staff permission to create or edit currencies/taxes.
        if (in_array($permission, ['currency.view', 'tax.view'], true)) {
            $candidatePermissions[] = 'sales.view';
        }
        // Keep existing finance roles working while allowing the new
        // tax/treasury/currency/bank permissions to be assigned separately.
        if (in_array($permission, [
            'tax.view', 'tax.create', 'tax.update', 'tax.delete',
            'treasury.view', 'treasury.create', 'treasury.update', 'treasury.delete',
            'currency.view', 'currency.create', 'currency.update', 'currency.delete',
            'bank.view', 'bank.create', 'bank.update', 'bank.delete',
        ], true)) {
            $candidatePermissions[] = 'finance.' . substr($permission, strpos($permission, '.') + 1);
        }
        $exists = Permission::query()->whereIn($identifier, $candidatePermissions)->exists();
        if (!$exists) {
            return $next($request);
        }

        abort_unless(
            collect($candidatePermissions)->contains(fn (string $candidate): bool => $user->hasPermission($candidate)),
            403,
            'You do not have permission to perform this action.'
        );
        return $next($request);
    }

    private function permissionFor(Request $request): ?string
    {
        $path = preg_replace('#^api/#', '', trim($request->path(), '/')) ?? trim($request->path(), '/');
        $segments = explode('/', $path);
        $resource = $segments[0] ?? '';
        if ($resource === 'inventory-transfer-requests') {
            if (($segments[1] ?? '') === 'products') return 'inventory.transfer_requests.view';
            if (($segments[2] ?? '') === 'approve' || ($segments[2] ?? '') === 'reject') return 'inventory.transfer_requests.approve';
            return strtoupper($request->method()) === 'GET'
                ? 'inventory.transfer_requests.view'
                : 'inventory.transfer_requests.create';
        }
        if ($resource === 'agri') {
            return 'agri_investment.' . match (true) {
                in_array(strtoupper($request->method()), ['GET', 'HEAD'], true) => 'view',
                ($segments[3] ?? '') === 'installments' => 'collect',
                str_starts_with($segments[3] ?? '', 'refund') => 'refund',
                ($segments[3] ?? '') === 'cancel', $request->isMethod('DELETE') => 'delete',
                $request->isMethod('POST') => 'create',
                default => 'update',
            };
        }
        if ($resource === 'products' && ($segments[1] ?? '') === 'by-branch') {
            return 'inventory.view';
        }
        $module = [
            'admin' => 'users', 'user' => 'users', 'role' => 'users', 'roles' => 'users', 'permissions' => 'users',
            'employee' => 'hr', 'employees' => 'hr', 'attendance' => 'hr', 'employee-financial-reports' => 'hr',
            'inventory' => 'inventory', 'product' => 'inventory', 'products' => 'inventory', 'warehouse' => 'inventory', 'warehouses' => 'inventory',
            'warehouse-stock' => 'inventory', 'offer' => 'inventory', 'category' => 'inventory', 'branch' => 'inventory',
            'color' => 'inventory', 'unit' => 'inventory', 'inventory-logs' => 'inventory', 'transfer' => 'inventory',
            'customer' => 'crm', 'customers' => 'crm', 'leads' => 'crm', 'deals' => 'crm', 'chat' => 'crm',
            'claims' => 'crm', 'pipeline-stages' => 'crm', 'application-form' => 'crm',
            'supplier' => 'purchasing', 'suppliers' => 'purchasing',
            'purchase' => 'purchasing', 'purchases' => 'purchasing',
            'purchases-orders' => 'purchasing', 'purchase-orders' => 'purchasing',
            'purchases-invoices' => 'purchasing', 'purchase-invoices' => 'purchasing',
            'purchase-returns' => 'purchasing', 'purchases-returns' => 'purchasing',
            'invoice' => 'sales', 'invoices' => 'sales', 'sales' => 'sales', 'pos' => 'sales',
            'sales-invoice' => 'sales', 'sales-invoices' => 'sales', 'sales-return' => 'sales',
            'sales-returns' => 'sales', 'invoice-return' => 'sales', 'invoice-returns' => 'sales',
            'return-invoices' => 'sales', 'sales-invoice-return' => 'sales', 'orders' => 'sales',
            'sales-representative' => 'representative', 'delevery-man' => 'representative', 'shifts' => 'sales',
            'currency' => 'currency', 'tax' => 'tax', 'bank' => 'bank', 'treasury' => 'treasury',
            'bank-movement' => 'bank', 'treasury-movement' => 'treasury', 'finance' => 'finance',
            'revenue' => 'finance', 'journal-entries' => 'finance', 'trials' => 'finance', 'index-sub-account' => 'finance',
            'reports' => 'reports', 'project' => 'projects', 'projects' => 'projects',
            'manufacturing' => 'manufacturing', 'boms' => 'manufacturing', 'work-centers' => 'manufacturing',
            'operations' => 'manufacturing', 'access-control' => 'access_control',
            'automotive' => 'automotive', 'automotive-service' => 'automotive', 'vehicles' => 'automotive', 'service-orders' => 'automotive', 'customer-portal' => 'automotive', 'technician-portal' => 'automotive',
            'ai' => 'ai_assistant', 'notifications' => 'notifications', 'workflow' => 'workflow',
            'whatsapp' => 'whatsapp', 'calendar' => 'google_calendar', 'google-integrations' => 'google_calendar',
            'tasks' => 'tasks', 'events' => 'tasks', 'industries' => 'industries', 'product-ledger' => 'product_ledger',
            'integrations' => 'integrations', 'email' => 'integrations', 'disconnect' => 'integrations',
            'media' => 'integrations', 'media-array' => 'integrations', 'media-upload-many' => 'integrations',
            'representative' => 'representative', 'dashboard' => 'dashboard', 'stats' => 'dashboard', 'overview' => 'dashboard', 'status' => 'dashboard',
            'activities' => 'reports', 'log' => 'reports', 'user-total-count-country' => 'reports', 'flat' => 'projects',
            'loyalty-points' => 'sales', 'admin-select' => 'users', 'tenants' => 'users',
        ][$resource] ?? null;

        if (!$module || in_array($resource, ['login', 'auth', 'get-admin'], true)) {
            return null;
        }

        if (in_array($resource, ['purchases-invoices', 'purchase-invoices'], true)
            && in_array(strtoupper($request->method()), ['PUT', 'PATCH'], true)) {
            return 'purchases-invoices.update';
        }

        if ($resource === 'automotive' && ($segments[1] ?? '') === 'reports'
            && in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            return 'automotive.reports.view';
        }

        if ($resource === 'employee-financial-reports') {
            return match (strtoupper($request->method())) {
                'GET', 'HEAD' => 'employee_financial_reports.view',
                default => 'employee_financial_reports.manage',
            };
        }

        // Sales representative reports expose sales/commission data and have
        // a dedicated permission so HR can be granted read-only access.
        if ($resource === 'sales-representative' && ($segments[2] ?? '') === 'report'
            && in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            return 'sales_representative_reports.view';
        }

        // The POS selector reads representatives for the employee's branch;
        // representative management remains protected by representative.*.
        if ($resource === 'sales-representative' && ($segments[1] ?? '') === 'index') {
            return 'sales.view';
        }

        // These endpoints use POST to fetch a paginated list; they still
        // require the read permission, not create permission.
        if (($segments[1] ?? '') === 'index') {
            return "{$module}.view";
        }

        $action = match (strtoupper($request->method())) {
            'GET', 'HEAD' => 'view',
            'POST' => 'create',
            'PUT', 'PATCH' => 'update',
            'DELETE' => 'delete',
            default => null,
        };

        return $action ? "{$module}.{$action}" : null;
    }
}
