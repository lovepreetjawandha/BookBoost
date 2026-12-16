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
        Schema::create('daily_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('public_token', 24)->unique();
            $table->date('campaign_date')->index();
            $table->enum('run_type', ['daily', 'test'])->default('daily')->index();
            $table->string('unique_daily_key', 32)->nullable()->unique();
            $table->enum('status', ['pending', 'dispatching', 'completed', 'completed_with_failures'])
                ->default('pending')
                ->index();
            $table->string('subject', 200);
            $table->longText('rendered_html');
            $table->longText('rendered_text');
            $table->string('batch_id', 64)->nullable()->index();
            $table->unsignedInteger('total_eligible')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('opened_count')->default(0);
            $table->unsignedInteger('clicked_count')->default(0);
            $table->unsignedInteger('proceeded_count')->default(0);
            $table->unsignedInteger('unsubscribed_count')->default(0);
            $table->unsignedInteger('bounced_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('summary_notified_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_campaigns');
    }
};
