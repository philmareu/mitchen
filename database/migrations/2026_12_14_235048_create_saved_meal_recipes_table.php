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
        Schema::create('saved_meal_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('saved_meal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            // The name of the recipe's variant to make; kept as text because revising a recipe replaces its variants.
            $table->string('variant')->nullable();
            // "Maybe a salad": never counts as missing.
            $table->boolean('is_optional')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_meal_recipes');
    }
};
