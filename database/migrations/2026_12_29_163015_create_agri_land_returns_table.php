<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('agri_land_returns')) {
            Schema::create('agri_land_returns', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agri_contract_id')->index();
                $table->timestamps();
            });
        }

        $this->add('agri_land_returns', [
            'tenant_id' => fn (Blueprint $t) => $t->unsignedBigInteger('tenant_id')->nullable()->index(),
            'agri_contract_plot_id' => fn (Blueprint $t) => $t->unsignedBigInteger('agri_contract_plot_id')->nullable()->index(),
            'agri_location_id' => fn (Blueprint $t) => $t->unsignedBigInteger('agri_location_id')->nullable()->index(),
            'plan_no' => fn (Blueprint $t) => $t->unsignedInteger('plan_no')->default(1),
            'plot_number' => fn (Blueprint $t) => $t->string('plot_number', 120)->nullable(),
            'feddan' => fn (Blueprint $t) => $t->decimal('feddan', 12, 3)->default(0),
            'value' => fn (Blueprint $t) => $t->decimal('value', 15, 2)->default(0),
            'refund_amount' => fn (Blueprint $t) => $t->decimal('refund_amount', 15, 2)->default(0),
            'discount' => fn (Blueprint $t) => $t->decimal('discount', 15, 2)->default(0),
            'crops' => fn (Blueprint $t) => $t->json('crops')->nullable(),
            'closes_contract' => fn (Blueprint $t) => $t->boolean('closes_contract')->default(false),
            'status' => fn (Blueprint $t) => $t->string('status', 20)->default('in_store'),
            'resold_contract_id' => fn (Blueprint $t) => $t->unsignedBigInteger('resold_contract_id')->nullable(),
            'return_date' => fn (Blueprint $t) => $t->date('return_date')->nullable(),
            'reason' => fn (Blueprint $t) => $t->string('reason', 500)->nullable(),
            'deleted_at' => fn (Blueprint $t) => $t->softDeletes(),
        ]);

        // أعمدة "مين عمل العملية" بنفس أسماء جدول سندات الصرف علشان HasCreatorActor يشتغل زي باقي الموديلات
        $creator = array_filter(Schema::getColumnListing('agri_contract_refunds'), fn ($c) => str_starts_with($c, 'created_by'));
        foreach (array_unique(['created_by', ...$creator]) as $column) {
            $this->add('agri_land_returns', [$column => fn (Blueprint $t) => $column === 'created_by' || str_ends_with($column, '_id')
                ? $t->unsignedBigInteger($column)->nullable()
                : $t->string($column)->nullable()]);
        }

        $this->add('agri_contract_plots', [
            'returned_at' => fn (Blueprint $t) => $t->timestamp('returned_at')->nullable(),
        ]);
        $this->add('agri_refund_installments', [
            'plan_no' => fn (Blueprint $t) => $t->unsignedInteger('plan_no')->default(1),
        ]);
        $this->add('agri_contracts', [
            'returned_total' => fn (Blueprint $t) => $t->decimal('returned_total', 15, 2)->default(0),
            'land_return_info' => fn (Blueprint $t) => $t->json('land_return_info')->nullable(),
        ]);
    }

    /** جدول agri_land_returns بيفضل: عليه حركات متسجلة في الحسابات */
    public function down(): void
    {
        Schema::table('agri_contract_plots', fn (Blueprint $t) => $t->dropColumn('returned_at'));
        Schema::table('agri_refund_installments', fn (Blueprint $t) => $t->dropColumn('plan_no'));
        Schema::table('agri_contracts', fn (Blueprint $t) => $t->dropColumn(['returned_total', 'land_return_info']));
    }

    /** يضيف العمود لو مش موجود، علشان الميجريشن يشتغل حتى لو عندك نسخة قديمة من الجدول */
    private function add(string $table, array $columns): void
    {
        foreach ($columns as $name => $define) {
            if (!Schema::hasColumn($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $define($t));
            }
        }
    }
};
