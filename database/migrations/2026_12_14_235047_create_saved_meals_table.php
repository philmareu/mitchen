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
        Schema::create('saved_meals', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // The meal it's usually for: breakfast, lunch, dinner or other.
            $table->string('meal', 16)->default('dinner');
            // One of the regulars. Off rests it without deleting it.
            $table->boolean('in_rotation')->default(true);
            // Its own times in minutes, for a meal with no recipes or when its recipes' don't say.
            $table->unsignedSmallInteger('hands_on_minutes')->nullable();
            $table->unsignedSmallInteger('total_minutes')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_meals');
    }
};
