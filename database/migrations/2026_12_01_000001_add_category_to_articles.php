<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Article categories (after-deploy D61): kajian-hadits, kajian-umum or mozaik. Existing articles keep none until
 * their author chooses one (D62). A version keeps the category it was published with; a review keeps the category
 * a reviewer set when approving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->string('category', 32)->nullable()->after('title');
        });

        Schema::table('article_versions', function (Blueprint $table) {
            $table->string('category', 32)->nullable()->after('title');
        });

        Schema::table('article_reviews', function (Blueprint $table) {
            $table->string('category', 32)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('article_reviews', fn (Blueprint $table) => $table->dropColumn('category'));
        Schema::table('article_versions', fn (Blueprint $table) => $table->dropColumn('category'));
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn('category'));
    }
};
