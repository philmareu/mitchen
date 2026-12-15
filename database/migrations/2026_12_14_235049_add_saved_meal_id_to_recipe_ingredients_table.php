<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('recipe_ingredients', function (Blueprint $table) {
            // A saved meal's own lines (the spaghetti, the bacon and eggs) belong to no recipe.
            $table->foreignId('saved_meal_id')->nullable()->after('recipe_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('recipe_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. A saved meal's own lines go with it: they have no recipe to keep them.
     */
    public function down(): void
    {
        DB::table('recipe_ingredients')->whereNull('recipe_id')->delete();

        Schema::table('recipe_ingredients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('saved_meal_id');
            $table->unsignedBigInteger('recipe_id')->nullable(false)->change();
        });
    }
};
