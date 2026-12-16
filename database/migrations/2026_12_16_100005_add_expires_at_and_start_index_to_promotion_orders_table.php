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
        Schema::table('promotion_orders', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->index()->after('paid_at');
            $table->index(['book_id', 'status', 'promotion_date'], 'promotion_orders_book_status_start_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('promotion_orders', function (Blueprint $table) {
            $table->dropIndex('promotion_orders_book_status_start_idx');
            $table->dropIndex(['expires_at']);
            $table->dropColumn('expires_at');
        });
    }
};
