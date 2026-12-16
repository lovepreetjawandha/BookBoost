<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->foreignId('genre_id')
                ->nullable()
                ->after('user_id')
                ->index()
                ->constrained('genres')
                ->restrictOnDelete();
        });

        $defaultGenreId = DB::table('genres')->where('slug', 'literary-fiction')->value('id')
            ?? DB::table('genres')->orderBy('id')->value('id');

        if ($defaultGenreId !== null) {
            DB::table('books')->whereNull('genre_id')->update(['genre_id' => $defaultGenreId]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->dropConstrainedForeignId('genre_id');
        });
    }
};
