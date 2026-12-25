<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('global_module_defaults')) {
            DB::table('global_module_defaults')->insertOrIgnore([
                'module_key' => 'agri_investment',
                'is_enabled' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('tenant_modules') && Schema::hasTable('tenants')) {
            $agriTenantIds = DB::table('tenants')->where('business_type', 'agri_investment')->pluck('id');
            foreach ($agriTenantIds as $tenantId) {
                DB::table('tenant_modules')->updateOrInsert(
                    ['tenant_id' => $tenantId, 'module_key' => 'agri_investment'],
                    ['is_enabled' => true, 'updated_at' => now(), 'created_at' => now()]
                );
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('global_module_defaults')) {
            DB::table('global_module_defaults')->where('module_key', 'agri_investment')->delete();
        }
        if (Schema::hasTable('tenant_modules')) {
            DB::table('tenant_modules')->where('module_key', 'agri_investment')->delete();
        }
    }
};
