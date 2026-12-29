<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agri_land_returns', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agri_contract_id')
                ->constrained('agri_contracts')
                ->cascadeOnDelete();

            $table->foreignId('agri_contract_plot_id')
                ->constrained('agri_contract_plots')
                ->restrictOnDelete();

            $table->decimal('feddan', 15, 3);
            $table->decimal('value', 15, 2)->default(0);

            $table->date('return_date')->nullable();
            $table->text('reason')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agri_land_returns');
    }
};