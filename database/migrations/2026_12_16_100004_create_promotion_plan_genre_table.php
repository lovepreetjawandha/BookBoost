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
        Schema::create('promotion_plan_genre', function (Blueprint $table) {
            $table->foreignId('promotion_plan_id')->constrained('promotion_plans')->cascadeOnDelete();
            $table->foreignId('genre_id')->constrained('genres')->restrictOnDelete();
            $table->primary(['promotion_plan_id', 'genre_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('promotion_plan_genre');
    }
};
