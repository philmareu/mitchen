<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('meal_plan_entries', function (Blueprint $table) {
            // A saved meal (several recipes and plain ingredients had together) instead of one recipe or words.
            $table->foreignId('saved_meal_id')->nullable()->after('recipe_id')->constrained()->cascadeOnDelete();
            // When a saved meal was marked as made: it has no cook log of its own to point at.
            $table->timestamp('made_at')->nullable()->after('cook_log_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('meal_plan_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('saved_meal_id');
            $table->dropColumn('made_at');
        });
    }
};
