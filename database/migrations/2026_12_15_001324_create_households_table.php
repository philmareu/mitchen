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
        Schema::create('households', function (Blueprint $table) {
            $table->id();
            // Who eats here and what they like, in the cook's words.
            $table->text('notes')->nullable();
            // How this week is for money and time, a note about it, and the day that was said.
            $table->string('week_budget', 16)->default('normal');
            $table->string('week_time', 16)->default('normal');
            $table->text('week_note')->nullable();
            $table->date('week_set_on')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('households');
    }
};
