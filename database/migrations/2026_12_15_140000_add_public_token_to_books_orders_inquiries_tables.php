<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $tables = [
        'books',
        'promotion_orders',
        'contact_inquiries',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->string('public_token', 24)->nullable()->after('id');
            });

            DB::table($tableName)
                ->whereNull('public_token')
                ->orderBy('id')
                ->chunkById(100, function ($rows) use ($tableName): void {
                    foreach ($rows as $row) {
                        DB::table($tableName)
                            ->where('id', $row->id)
                            ->update(['public_token' => $this->generateUniqueTokenForTable($tableName)]);
                    }
                });

            Schema::table($tableName, function (Blueprint $table): void {
                $table->string('public_token', 24)->nullable(false)->unique()->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropUnique(['public_token']);
                $table->dropColumn('public_token');
            });
        }
    }

    private function generateUniqueTokenForTable(string $tableName): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $token = Str::random(24);

            if (! DB::table($tableName)->where('public_token', $token)->exists()) {
                return $token;
            }
        }

        throw new RuntimeException(sprintf('Unable to backfill unique public_token for table %s.', $tableName));
    }
};
