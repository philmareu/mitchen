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
        Schema::table('recipes', function (Blueprint $table) {
            // How long it keeps the cook busy, and how long from starting to the table, in minutes.
            $table->unsignedSmallInteger('hands_on_minutes')->nullable()->after('servings');
            $table->unsignedSmallInteger('total_minutes')->nullable()->after('hands_on_minutes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn(['hands_on_minutes', 'total_minutes']);
        });
    }
};
