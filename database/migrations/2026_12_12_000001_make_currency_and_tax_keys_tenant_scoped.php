<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('currencies') && Schema::hasColumn('currencies', 'tenant_id')) {
            Schema::table('currencies', function (Blueprint $table): void {
                $table->dropUnique('currencies_code_unique');
                $table->unique(['tenant_id', 'code'], 'currencies_tenant_code_unique');
            });
        }

        if (Schema::hasTable('taxes') && Schema::hasColumn('taxes', 'tenant_id')) {
            Schema::table('taxes', function (Blueprint $table): void {
                $table->dropUnique('taxes_name_unique');
                $table->unique(['tenant_id', 'name'], 'taxes_tenant_name_unique');
            });
        }
    }

    public function down(): void
    {
        // Do not restore globally unique currency/tax names: tenants need independent defaults.
        if (Schema::hasTable('currencies')) {
            Schema::table('currencies', function (Blueprint $table): void {
                $table->dropUnique('currencies_tenant_code_unique');
            });
        }

        if (Schema::hasTable('taxes')) {
            Schema::table('taxes', function (Blueprint $table): void {
                $table->dropUnique('taxes_tenant_name_unique');
            });
        }
    }
};
