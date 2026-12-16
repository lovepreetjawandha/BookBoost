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
        Schema::create('daily_campaign_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('public_token', 24)->unique();
            $table->foreignId('campaign_id')->constrained('daily_campaigns')->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained('newsletter_subscribers')->cascadeOnDelete();
            $table->string('recipient_email', 255);
            $table->enum('status', ['pending', 'processing', 'sent', 'failed'])->default('pending');
            $table->string('brevo_message_id', 191)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('clicked_at')->nullable();
            $table->unsignedInteger('click_count')->default(0);
            $table->timestamp('proceeded_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamp('bounced_at')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'subscriber_id'], 'campaign_deliveries_unique');
            $table->index(['campaign_id', 'status'], 'campaign_deliveries_status_idx');
            $table->index(['campaign_id', 'opened_at', 'clicked_at'], 'campaign_deliveries_engagement_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_campaign_deliveries');
    }
};
