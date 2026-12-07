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
        Schema::create('meal_plan_entries', function (Blueprint $table) {
            $table->id();
            $table->date('planned_on')->index();
            // breakfast, lunch, dinner, or other for anything else (a snack, a batch of pickles).
            $table->string('meal', 16);
            // A recipe, or just words in `name` ("Leftovers", "Out for pizza").
            $table->foreignId('recipe_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            // The name of the recipe's variant to make; kept as text because revising a recipe replaces its variants.
            $table->string('variant')->nullable();
            $table->decimal('scale', 5, 2)->default(1);
            $table->text('note')->nullable();
            // The recipe's ahead-of-time tasks already done for this meal, as written.
            $table->json('prep_done')->nullable();
            // The cook log entry from making it; null until then.
            $table->foreignId('cook_log_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meal_plan_entries');
    }
};
