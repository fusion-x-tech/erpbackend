<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STOCK_TABLES = ['products', 'product_warehouse'];

    public function up(): void
    {
        foreach (self::STOCK_TABLES as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'stock')) {
                continue;
            }

            if (Schema::getColumnType($tableName, 'stock') !== 'decimal') {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->decimal('stock', 18, 6)->default(0)->change();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::STOCK_TABLES as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'stock')) {
                continue;
            }

            $hasFractionalStock = DB::table($tableName)
                ->whereRaw('ABS(stock - ROUND(stock)) > 0.0000001')
                ->exists();

            if ($hasFractionalStock) {
                throw new RuntimeException("Cannot roll back fractional inventory precision while {$tableName}.stock contains fractional quantities.");
            }
        }

        foreach (self::STOCK_TABLES as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'stock')) {
                continue;
            }
            if (Schema::getColumnType($tableName, 'stock') === 'decimal') {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->integer('stock')->default(0)->change();
                });
            }
        }
    }
};
