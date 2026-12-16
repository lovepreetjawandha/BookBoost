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
        Schema::create('genres', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('slug', 80)->unique();
            $table->boolean('active')->default(true)->index();
            $table->timestamps();
        });

        $now = now();
        $baselineGenres = [
            ['name' => 'Romance', 'slug' => 'romance'],
            ['name' => 'Horror', 'slug' => 'horror'],
            ['name' => "Children's", 'slug' => 'childrens'],
            ['name' => 'Fantasy', 'slug' => 'fantasy'],
            ['name' => 'Mystery', 'slug' => 'mystery'],
            ['name' => 'Thriller', 'slug' => 'thriller'],
            ['name' => 'Sci-Fi', 'slug' => 'sci-fi'],
            ['name' => 'Literary Fiction', 'slug' => 'literary-fiction'],
            ['name' => 'Non-Fiction', 'slug' => 'non-fiction'],
        ];

        $rows = array_map(
            static fn (array $genre): array => [
                'name' => $genre['name'],
                'slug' => $genre['slug'],
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $baselineGenres
        );

        DB::table('genres')->insertOrIgnore($rows);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('genres');
    }
};
