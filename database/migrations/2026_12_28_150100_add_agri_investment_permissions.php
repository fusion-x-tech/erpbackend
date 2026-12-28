<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'view' => 'عرض الاستثمار الزراعي',
        'create' => 'إنشاء العقود والأراضي',
        'update' => 'تعديل الأراضي والخدمات',
        'delete' => 'إلغاء العقود وحذف الأراضي',
        'collect' => 'تحصيل الأقساط',
        'refund' => 'استرجاع المبالغ للعملاء',
    ];

    // الأدوار اللي كانت بتشوف الموديول فعلا قبل إضافة الصلاحيات
    private const ROLE_GRANTS = [
        'admin' => ['view', 'create', 'update', 'delete', 'collect', 'refund'],
        'manager' => ['view', 'create', 'update', 'delete', 'collect', 'refund'],
        'accountant' => ['view', 'create', 'update', 'collect', 'refund'],
        'sales' => ['view', 'create', 'collect'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('permissions')) return;

        $column = Schema::hasColumn('permissions', 'key') ? 'key' : 'slug';
        $ids = [];
        foreach (self::PERMISSIONS as $action => $label) {
            $key = "agri_investment.{$action}";
            $values = ['updated_at' => now(), 'created_at' => now()];
            foreach (['key' => $key, 'slug' => $key, 'name' => ucfirst($action) . ' Agricultural Investment', 'name_ar' => $label, 'module' => 'agri_investment'] as $field => $value) {
                if (Schema::hasColumn('permissions', $field)) $values[$field] = $value;
            }
            DB::table('permissions')->updateOrInsert([$column => $key], $values);
            $ids[$action] = DB::table('permissions')->where($column, $key)->value('id');
        }

        if (!Schema::hasTable('role_permissions') || !Schema::hasColumn('tenants', 'business_type')) return;

        $roles = DB::table('roles')
            ->join('tenants', 'tenants.id', '=', 'roles.tenant_id')
            ->where('tenants.business_type', 'agri_investment')
            ->select('roles.id', 'roles.name')->get();
        foreach ($roles as $role) {
            foreach (self::ROLE_GRANTS[strtolower(trim($role->name))] ?? [] as $action) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $ids[$action]]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('permissions')) return;
        $column = Schema::hasColumn('permissions', 'key') ? 'key' : 'slug';
        DB::table('permissions')->where($column, 'like', 'agri_investment.%')->delete();
    }
};
