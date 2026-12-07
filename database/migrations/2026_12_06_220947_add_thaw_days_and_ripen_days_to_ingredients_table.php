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
        Schema::table('ingredients', function (Blueprint $table) {
            // Days ahead to take it out of the freezer for a planned meal; 0 = cooked from frozen, null = the aisle's usual.
            $table->unsignedSmallInteger('thaw_days')->nullable()->after('season');
            // Days it takes to ripen after it's bought, so a planned meal says when to buy it by.
            $table->unsignedSmallInteger('ripen_days')->nullable()->after('thaw_days');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropColumn(['thaw_days', 'ripen_days']);
        });
    }
};
