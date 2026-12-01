<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelling an award (after-deploy D66): it stays on record with who cancelled it, when and why. One live award
 * per scholarship, mahasantri and semester, so the same scholarship can be awarded again after a cancellation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scholarship_awards', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('note');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable()->after('cancelled_by');

            $table->dropUnique(['scholarship_id', 'student_id', 'semester_id']);
            // The foreign key on scholarship_id used the unique index; it gets its own.
            $table->index('scholarship_id');
            $table->index('cancelled_by');
        });

        DB::statement('create unique index scholarship_awards_one_live on scholarship_awards (scholarship_id, student_id, semester_id) where cancelled_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index scholarship_awards_one_live');

        Schema::table('scholarship_awards', function (Blueprint $table) {
            $table->unique(['scholarship_id', 'student_id', 'semester_id']);
            $table->dropIndex(['scholarship_id']);
            $table->dropIndex(['cancelled_by']);
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason']);
        });
    }
};
