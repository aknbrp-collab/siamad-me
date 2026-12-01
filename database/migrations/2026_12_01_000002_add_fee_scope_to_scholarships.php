<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scholarships for chosen fees (after-deploy D65). A scholarship without fee types covers every fee, as before.
 * A discount line keeps the fee types it covered when it was made (`covers`, null = every fee), so changing a
 * scholarship later never moves discounts already on bills.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_type_scholarship', function (Blueprint $table) {
            $table->foreignId('scholarship_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_type_id')->constrained()->restrictOnDelete();
            $table->primary(['scholarship_id', 'fee_type_id']);
            $table->index('fee_type_id');
        });

        Schema::table('bill_lines', function (Blueprint $table) {
            $table->json('covers')->nullable()->after('months');
        });
    }

    public function down(): void
    {
        Schema::table('bill_lines', fn (Blueprint $table) => $table->dropColumn('covers'));
        Schema::dropIfExists('fee_type_scholarship');
    }
};
