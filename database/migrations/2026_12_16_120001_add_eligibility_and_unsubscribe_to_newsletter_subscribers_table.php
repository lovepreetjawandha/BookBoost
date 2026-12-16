<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('newsletter_subscribers', function (Blueprint $table): void {
            $table->enum('status', ['subscribed', 'unsubscribed', 'bounced'])
                ->default('subscribed')
                ->after('email');
            $table->string('unsubscribe_token', 24)
                ->nullable()
                ->after('status');
            $table->timestamp('unsubscribed_at')
                ->nullable()
                ->after('subscribed_at');
            $table->timestamp('bounced_at')
                ->nullable()
                ->after('unsubscribed_at');
        });

        DB::table('newsletter_subscribers')
            ->whereNull('unsubscribe_token')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('newsletter_subscribers')
                        ->where('id', $row->id)
                        ->update(['unsubscribe_token' => $this->generateUniqueUnsubscribeToken()]);
                }
            });

        Schema::table('newsletter_subscribers', function (Blueprint $table): void {
            $table->string('unsubscribe_token', 24)->nullable(false)->unique()->change();
            $table->index(['status', 'id'], 'subscribers_status_id_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('newsletter_subscribers', function (Blueprint $table): void {
            $table->dropIndex('subscribers_status_id_idx');
            $table->dropUnique(['unsubscribe_token']);
            $table->dropColumn([
                'status',
                'unsubscribe_token',
                'unsubscribed_at',
                'bounced_at',
            ]);
        });
    }

    private function generateUniqueUnsubscribeToken(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $token = Str::random(24);

            if (! DB::table('newsletter_subscribers')->where('unsubscribe_token', $token)->exists()) {
                return $token;
            }
        }

        throw new RuntimeException('Unable to backfill unique unsubscribe_token for newsletter_subscribers.');
    }
};
