
    <?php

    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    return new class extends Migration
    {
        public function up(): void
        {
            if (!Schema::hasTable('agri_contracts')) {
                return;
            }

            Schema::table('agri_contracts', function (Blueprint $table) {

                // Keep the legacy users relationship,
                // but allow contracts created by Admin or Employee.
                if (Schema::hasColumn('agri_contracts', 'created_by')) {
                    $table->unsignedBigInteger('created_by')
                        ->nullable()
                        ->change();
                }

                // Polymorphic creator type.
                if (!Schema::hasColumn('agri_contracts', 'created_by_type')) {
                    $table->string('created_by_type')
                        ->nullable()
                        ->after('created_by');
                }

                // Polymorphic creator ID.
                if (!Schema::hasColumn('agri_contracts', 'created_by_id')) {
                    $table->unsignedBigInteger('created_by_id')
                        ->nullable()
                        ->after('created_by_type');
                }
            });
        }

        public function down(): void
        {
            if (!Schema::hasTable('agri_contracts')) {
                return;
            }

            Schema::table('agri_contracts', function (Blueprint $table) {

                if (
                    Schema::hasColumn('agri_contracts', 'created_by_type') &&
                    Schema::hasColumn('agri_contracts', 'created_by_id')
                ) {
                    $table->dropColumn([
                        'created_by_type',
                        'created_by_id',
                    ]);
                } elseif (Schema::hasColumn('agri_contracts', 'created_by_type')) {
                    $table->dropColumn('created_by_type');
                } elseif (Schema::hasColumn('agri_contracts', 'created_by_id')) {
                    $table->dropColumn('created_by_id');
                }
            });

            // created_by remains nullable intentionally to avoid
            // breaking existing contracts that have NULL creators.
        }
    };
