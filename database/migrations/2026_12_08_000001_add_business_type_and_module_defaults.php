<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenants') && !Schema::hasColumn('tenants', 'business_type')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->string('business_type', 40)->default('general')->index();
            });
        }

        if (!Schema::hasTable('global_module_defaults')) {
            Schema::create('global_module_defaults', function (Blueprint $table): void {
                $table->id();
                $table->string('module_key', 80)->unique();
                $table->boolean('is_enabled')->default(false);
                $table->timestamps();
            });
        }

        $now = now();
        foreach (['manufacturing', 'manufacturing_setup', 'projects'] as $moduleKey) {
            DB::table('global_module_defaults')->insertOrIgnore([
                'module_key' => $moduleKey,
                'is_enabled' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('global_module_defaults');
        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'business_type')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->dropColumn('business_type');
            });
        }
    }
};
