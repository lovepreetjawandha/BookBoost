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
        Schema::create('promotion_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('book_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('promotion_plans')->restrictOnDelete();
            $table->date('promotion_date')->index();
            $table->date('promotion_ends_at')->index();
            $table->decimal('amount', 8, 2);
            $table->enum('status', ['pending', 'paid', 'failed'])->default('pending')->index();
            $table->string('stripe_payment_intent_id', 120)->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'promotion_date', 'promotion_ends_at'], 'promotion_orders_status_dates_idx');
            $table->index(['book_id', 'status', 'promotion_ends_at'], 'promotion_orders_book_status_end_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('promotion_orders');
    }
};
