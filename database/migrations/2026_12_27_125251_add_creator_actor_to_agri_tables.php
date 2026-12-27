<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Check these names against your database.
    private array $tables = [
        'agri_contracts',
        'agri_contract_refunds',
        'agri_installment_payments',
    ];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            if (!Schema::hasTable($name) || !Schema::hasColumn($name, 'created_by')) {
                echo "Skipped: {$name} (table or created_by column not found)\n";
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('created_by')->nullable()->change();
            });

            if (!Schema::hasColumn($name, 'created_by_type')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('created_by_type')->nullable()->after('created_by');
                });
            }

            if (!Schema::hasColumn($name, 'created_by_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->unsignedBigInteger('created_by_id')->nullable()->after('created_by_type');
                });
            }

            // Old rows were all linked to the users table.
            DB::table($name)
                ->whereNotNull('created_by')
                ->whereNull('created_by_id')
                ->update([
                    'created_by_type' => (new User)->getMorphClass(),
                    'created_by_id' => DB::raw('created_by'),
                ]);
        }
    }

    public function down(): void
    {
        // Left empty on purpose: the columns may belong to the earlier migration,
        // and dropping them would lose who created each record.
    }
};