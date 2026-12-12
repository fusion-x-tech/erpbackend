<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->scopeUniqueKey('currencies', 'code', 'currencies_tenant_code_unique');
        $this->scopeUniqueKey('taxes', 'name', 'taxes_tenant_name_unique');
    }

    private function scopeUniqueKey(string $tableName, string $column, string $tenantIndex): void
    {
        if (!Schema::hasTable($tableName)
            || !Schema::hasColumn($tableName, 'tenant_id')
            || !Schema::hasColumn($tableName, $column)) {
            return;
        }

        // Existing installations may have a differently named unique index.
        foreach (Schema::getIndexes($tableName) as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === [$column]) {
                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->dropUnique($index['name']);
                });
            }
        }

        $hasTenantIndex = collect(Schema::getIndexes($tableName))->contains(
            fn (array $index): bool => (bool) ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['tenant_id', $column]
        );

        if (!$hasTenantIndex) {
            Schema::table($tableName, function (Blueprint $table) use ($column, $tenantIndex): void {
                $table->unique(['tenant_id', $column], $tenantIndex);
            });
        }
    }

    public function down(): void
    {
        // Keep these identities tenant-scoped on rollback; global unique keys would reject valid tenants.
        foreach ([
            'currencies' => 'currencies_tenant_code_unique',
            'taxes' => 'taxes_tenant_name_unique',
        ] as $tableName => $indexName) {
            if (!Schema::hasTable($tableName)) continue;

            $exists = collect(Schema::getIndexes($tableName))->contains(
                fn (array $index): bool => ($index['name'] ?? '') === $indexName
            );
            if ($exists) {
                Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                    $table->dropUnique($indexName);
                });
            }
        }
    }
};
