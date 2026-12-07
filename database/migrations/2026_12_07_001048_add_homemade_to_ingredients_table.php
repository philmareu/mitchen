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
        Schema::table('ingredients', function (Blueprint $table) {
            // The recipe a homemade ingredient is made from, and which of its variants (by name; null = as written).
            $table->foreignId('made_from_recipe_id')->nullable()->after('lead_days')->constrained('recipes')->nullOnDelete();
            $table->string('made_from_variant')->nullable()->after('made_from_recipe_id');
            // How much a batch makes, to put away once it's made.
            $table->decimal('batch_amount', 10, 3)->nullable()->after('made_from_variant');
            $table->string('batch_unit', 16)->nullable()->after('batch_amount');
        });

        // "Make ahead" is now "homemade": made by the cook, whether or not a batch takes days.
        DB::table('ingredients')->where('sourcing', 'make_ahead')->update(['sourcing' => 'homemade']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('ingredients')->where('sourcing', 'homemade')->update(['sourcing' => 'make_ahead']);

        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('made_from_recipe_id');
            $table->dropColumn(['made_from_variant', 'batch_amount', 'batch_unit']);
        });
    }
};
