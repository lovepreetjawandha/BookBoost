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
        Schema::table('promotion_plans', function (Blueprint $table) {
            $table->boolean('all_genres')->default(false)->after('active');
            $table->boolean('requires_free_book')->default(false)->after('all_genres');
            $table->json('allowed_weekdays')->nullable()->after('requires_free_book');
            $table->unsignedSmallInteger('cooldown_days')->default(30)->after('allowed_weekdays');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('promotion_plans', function (Blueprint $table) {
            $table->dropColumn([
                'all_genres',
                'requires_free_book',
                'allowed_weekdays',
                'cooldown_days',
            ]);
        });
    }
};
