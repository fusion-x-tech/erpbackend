<?php

namespace App\Http\Controllers;

use App\Helpers\JsonResponse;
use App\Http\Requests\AdminRequest;
use App\Http\Resources\AdminResource;
use App\Http\Resources\EmployeeResource;
use App\Interfaces\AdminRepositoryInterface;
use App\Models\Admin;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\TenantModule;
use App\Services\TenantDefaultsProvisioner;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminController extends BaseController
{
    protected mixed $crudRepository;

    public function __construct(AdminRepositoryInterface $pattern)
    {
        $this->crudRepository = $pattern;
    }

    public function index()
    {
        try {
            $admin = AdminResource::collection($this->crudRepository->all(
                [],
                [],
                ['*']
            ));
            return $admin->additional(JsonResponse::success());
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }

public function store(AdminRequest $request)
{
    try {
        $data = $request->validated();
        $requestedBusinessType = $data['business_type'] ?? 'general';
        unset($data['business_type']);
        $actor = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Existing authenticated user creates an admin
        |--------------------------------------------------------------------------
        */
        if ($actor && !($actor->super_admin ?? false)) {

            $data['tenant_id'] = $actor->tenant_id;

            // Get Admin role belonging to the same tenant
            $data['role_id'] = \App\Models\Role::withoutGlobalScopes()
                ->where('tenant_id', $actor->tenant_id)
                ->where('name', 'Admin')
                ->value('id');

            if (!$data['role_id']) {
                throw new Exception(
                    'Admin role not found for this tenant.'
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Public Workspace Registration
        |--------------------------------------------------------------------------
        */
        elseif (!$actor) {

            $tenant = DB::transaction(function () use ($data, $requestedBusinessType): Tenant {

                /*
                |--------------------------------------------------------------------------
                | Create Tenant
                |--------------------------------------------------------------------------
                */

                $baseSlug = Str::slug(
                    $data['name'] ?? Str::before($data['email'], '@')
                ) ?: 'workspace';

                $slug = $baseSlug;
                $suffix = 1;

                while (
                    Tenant::withoutGlobalScopes()
                        ->where('slug', $slug)
                        ->exists()
                ) {
                    $slug = $baseSlug . '-' . (++$suffix);
                }

                $tenant = Tenant::withoutGlobalScopes()->create([
                    'name' => $data['name'] ?? $slug,
                    'slug' => $slug,
                    'business_type' => $requestedBusinessType,
                    'status' => 'trial',
                    'plan' => 'trial',
                    'trial_starts_at' => now(),
                    'trial_ends_at' => now()->addDays(5),
                    'subscription_status' => 'trial',
                ]);

                /*
                |--------------------------------------------------------------------------
                | Enable Default Modules
                |--------------------------------------------------------------------------
                */

                $activityModules = match ($tenant->business_type) {
                    'manufacturing' => ['manufacturing', 'manufacturing_setup'],
                    'contracting' => ['projects'],
                    default => [],
                };
                $globalDefaults = DB::table('global_module_defaults')->pluck('is_enabled', 'module_key')->all();
                foreach (TenantModule::available() as $moduleKey) {
                    $activityModule = in_array($moduleKey, ['manufacturing', 'manufacturing_setup', 'projects'], true);
                    $isEnabled = !$activityModule || (in_array($moduleKey, $activityModules, true) && (bool) ($globalDefaults[$moduleKey] ?? false));

                    TenantModule::withoutGlobalScopes()->create([
                        'tenant_id' => $tenant->id,
                        'module_key' => $moduleKey,
                        'is_enabled' => $isEnabled,
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Create Default Roles
                |--------------------------------------------------------------------------
                */

                $roleNames = [
                    'Admin',
                    'Manager',
                    'Sales',
                    'Purchasing',
                    'Accountant',
                    'Cashier',
                    'Warehouse',
                    'HR',
                    'Customer Support',
                    'Viewer',
                ];

                $permissions = \App\Models\Permission::query()
                    ->pluck('id');

                foreach ($roleNames as $roleName) {

                    $role = \App\Models\Role::withoutGlobalScopes()->create([
                        'tenant_id' => $tenant->id,
                        'name' => $roleName,
                    ]);

                    /*
                    |--------------------------------------------------------------------------
                    | Admin gets all permissions
                    |--------------------------------------------------------------------------
                    */

                    if ($roleName === 'Admin') {
                        $role->permissions()->sync($permissions);
                    }
                }

                app(TenantDefaultsProvisioner::class)->provision($tenant);

                return $tenant;
            });

            /*
            |--------------------------------------------------------------------------
            | Assign Tenant
            |--------------------------------------------------------------------------
            */

            $data['tenant_id'] = $tenant->id;
            $data['super_admin'] = false;
            $data['currency'] = $data['currency'] ?? TenantDefaultsProvisioner::DEFAULT_CURRENCY_CODE;

            /*
            |--------------------------------------------------------------------------
            | Assign Admin Role
            |--------------------------------------------------------------------------
            */

            $data['role_id'] = \App\Models\Role::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('name', 'Admin')
                ->value('id');

            if (!$data['role_id']) {
                throw new Exception(
                    'Default Admin role not found for this tenant.'
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Create Admin
        |--------------------------------------------------------------------------
        */

        $admin = $this->crudRepository->create($data);

        /*
        |--------------------------------------------------------------------------
        | Upload Logo
        |--------------------------------------------------------------------------
        */

        if (request('logo') !== null) {
            $this->crudRepository->AddMediaCollection(
                'logo',
                $admin,
                'logo'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return new AdminResource($admin);

    } catch (Exception $e) {

        return JsonResponse::respondError(
            $e->getMessage()
        );
    }
}

    public function show(Admin $admin): ?\Illuminate\Http\JsonResponse
    {
        try {
            return JsonResponse::respondSuccess('Item Fetched Successfully', new AdminResource($admin));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }


    public function update(AdminRequest $request, Admin $admin)
    {
        try {
            $this->crudRepository->update($request->validated(), $admin->id);
            if (request('logo') !== null) {
                $network = Admin::find($admin->id);
                $this->crudRepository->AddMediaCollection('logo', $network, 'logo');
            }
             if (request('logo_icon') !== null) {
                $network = Admin::find($admin->id);
                $this->crudRepository->AddMediaCollection('logo_icon', $network, 'logo_icon');
            }
            activity()->performedOn($admin)->withProperties(['attributes' => $admin])->log('update');
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_UPDATED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }


    public function destroy(Request $request): ?\Illuminate\Http\JsonResponse
    {
        try {
            $this->crudRepository->deleteRecords('admins', $request['items']);
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_DELETED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }

    public function restore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $this->crudRepository->restoreItem(Admin::class, $request['items']);
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_RESTORED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }




    public function forceDelete(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $this->crudRepository->deleteRecordsFinial(Admin::class, $request['items']);
            return JsonResponse::respondSuccess(trans(JsonResponse::MSG_FORCE_DELETED_SUCCESSFULLY));
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage());
        }
    }

   public function login(Request $request): \Illuminate\Http\JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['nullable', 'email'],
            'identifier' => ['nullable', 'string'],
            'password' => ['required', 'string'],
        ]);
        $credentials['email'] = $credentials['email'] ?? $credentials['identifier'] ?? null;
        if (!$credentials['email']) {
            return response()->json(['message' => 'Email is required'], 422);
        }

        // 🔹 محاولة تسجيل الدخول كـ Admin
        $admin = Admin::where('email', $credentials['email'])->first();

        if ($admin) {
            // تحديث الـ hash إذا لازم
            if ($admin->password && Hash::needsRehash($admin->password)) {
                $admin->password = Hash::make($credentials['password']);
                $admin->save();
            }

            if ($admin->password && Hash::check($credentials['password'], $admin->password)) {
                if ($blocked = $this->tenantLoginBlock($admin)) return $blocked;
                activity()->performedOn($admin)->withProperties(['attributes' => $admin])->log('login');

                $token = $admin->createToken('admin-token')->plainTextToken;

                return response()->json([
                    'type' => 'admin',
                    'data' => new AdminResource($admin),
                    'token' => $token,
                ]);
            }
        }

        // 🔹 محاولة تسجيل الدخول كـ Employee
        $employee = Employee::where('email', $credentials['email'])->first();

        if ($employee && Hash::check($credentials['password'], $employee->password)) {
            if ($blocked = $this->tenantLoginBlock($employee)) return $blocked;
            $token = $employee->createToken('employee-token')->plainTextToken;

            return response()->json([
                'type' => 'employee',
                'data' => array_merge(
                    (new EmployeeResource($employee))->resolve(),
                    [
                        'company_profile' => $this->companyProfileForTenant($employee->tenant_id),
                        'business_type' => Tenant::withoutGlobalScopes()->whereKey($employee->tenant_id)->value('business_type') ?? 'general',
                    ]
                ),
                'token' => $token,
            ]);
        }

        // 🔹 إذا لا Admin ولا Employee
        return response()->json([
            'result' => 'Error',
            'message' => 'Invalid credentials',
        ], 401);
    }

    private function tenantLoginBlock(object $user): ?\Illuminate\Http\JsonResponse
    {
        if (($user->super_admin ?? false) || !$user->tenant_id) return null;
        $tenant = Tenant::withoutGlobalScopes()->find($user->tenant_id);
        if (!$tenant) return response()->json(['message' => 'Your workspace is unavailable.', 'code' => 'tenant_unavailable'], 403);
        if ($tenant->status === 'suspended' || $tenant->subscription_status === 'suspended') {
            return response()->json(['message' => 'Your workspace is suspended. Please contact support.', 'code' => 'tenant_suspended'], 403);
        }
        if ($tenant->status === 'expired' || $tenant->subscription_status === 'expired') {
            return response()->json(['message' => 'Your subscription has expired. Please subscribe to continue.', 'code' => 'subscription_expired'], 402);
        }
        if ($tenant->subscription_status === 'trial' && $tenant->trial_ends_at?->isPast()) {
            return response()->json(['message' => 'Your free trial has ended. Please subscribe to continue.', 'code' => 'trial_expired'], 402);
        }
        return null;
    }

    public function logout()
    {
        try {
            auth('admins')->user()->tokens()->delete();
            return response()->json(['message' => 'Successfully logged out']);
        } catch (Exception $e) {
            return JsonResponse::respondError($e->getMessage(), 401);
        }
    }

    public function getCurrentAdmin()
    {
        try {

           $user = auth()->user();

        if ($user instanceof \App\Models\Admin) {
            return response()->json([
                'type' => 'admin',
                'data' => new AdminResource($user)
            ]);
        }

        if ($user instanceof \App\Models\Employee) {
            return response()->json([
                'type' => 'employee',
                'data' => array_merge(
                    (new EmployeeResource($user))->resolve(),
                    [
                        'company_profile' => $this->companyProfileForTenant($user->tenant_id),
                        'business_type' => Tenant::withoutGlobalScopes()->whereKey($user->tenant_id)->value('business_type') ?? 'general',
                    ]
                ),
            ]);
        }


            return response()->json([
                'status' => false,
                'message' => 'غير مصرح'
            ], 401);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    private function companyProfileForTenant(?int $tenantId): ?array
    {
        if (!$tenantId) {
            return null;
        }

        $admin = Admin::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->first();

        if (!$admin) {
            return null;
        }

        return [
            'name' => $admin->name,
            'name_ar' => $admin->name_ar,
            'logo_url' => $admin->getFirstMediaUrl('logo'),
            'logo_icon_url' => $admin->getFirstMediaUrl('logo_icon'),
            'address' => $admin->address,
            'phone' => $admin->phone,
            'email' => $admin->email,
            'tax_id' => $admin->tax_id,
            'commercial_register' => $admin->commercial_register,
            'website' => $admin->website,
            'currency' => $admin->currency,
        ];
    }


    /////////////////////////////// testing activity log ///////////////////////////////
}
