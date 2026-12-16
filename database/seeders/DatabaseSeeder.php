<?php

namespace Database\Seeders;

use App\Models\Book;
use App\Models\Genre;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database idempotently.
     */
    public function run(): void
    {
        $this->seedUser(
            name: 'BookBoost Admin',
            email: 'admin@bookboost.test',
            password: 'Admin@BookBoost123!',
            role: User::ROLE_ADMIN,
        );

        $elena = $this->seedUser(
            name: 'Elena Vance',
            email: 'elena@bookboost.test',
            password: 'Author@BookBoost123!',
            role: User::ROLE_AUTHOR,
        );

        $marcus = $this->seedUser(
            name: 'Marcus Thorne',
            email: 'marcus@bookboost.test',
            password: 'Author@BookBoost123!',
            role: User::ROLE_AUTHOR,
        );

        $genres = $this->seedGenres();
        $plans = $this->seedPromotionPlans($genres);
        $books = $this->seedBooks($elena, $marcus, $genres);

        $this->seedActivePromotions($books, $plans);
    }

    /**
     * @return array<string, Genre>
     */
    private function seedGenres(): array
    {
        $definitions = [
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

        $genres = [];
        foreach ($definitions as $genreData) {
            $genres[$genreData['slug']] = Genre::updateOrCreate(
                ['slug' => $genreData['slug']],
                [
                    'name' => $genreData['name'],
                    'active' => true,
                ]
            );
        }

        return $genres;
    }

    private function seedUser(string $name, string $email, string $password, string $role): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->name = $name;
        $user->password = Hash::make($password);
        $user->email_verified_at ??= now();
        $user->role = $role;
        $user->save();

        return $user;
    }

    /**
     * @param  array<string, Genre>  $genres
     * @return array<string, PromotionPlan>
     */
    private function seedPromotionPlans(array $genres): array
    {
        $canonicalSlugs = [
            'pillowtalkbooks',
            '13-horror-street',
            'momma-says-read',
            'perma-free',
        ];

        PromotionPlan::query()
            ->whereNotIn('slug', $canonicalSlugs)
            ->update(['active' => false]);

        $definitions = [
            [
                'attributes' => [
                    'name' => 'Pillowtalkbooks',
                    'slug' => 'pillowtalkbooks',
                    'price' => '19.00',
                    'duration_days' => 1,
                    'description' => 'Single-day Romance spotlight featured across our Romance reader digest and homepage showcase.',
                    'active' => true,
                    'all_genres' => false,
                    'requires_free_book' => false,
                    'allowed_weekdays' => null,
                    'cooldown_days' => 30,
                ],
                'genre_ids' => [$genres['romance']->id],
            ],
            [
                'attributes' => [
                    'name' => '13 Horror Street',
                    'slug' => '13-horror-street',
                    'price' => '29.00',
                    'duration_days' => 1,
                    'description' => 'Single-day Horror feature placing chilling reads in front of dedicated horror subscribers.',
                    'active' => true,
                    'all_genres' => false,
                    'requires_free_book' => false,
                    'allowed_weekdays' => null,
                    'cooldown_days' => 30,
                ],
                'genre_ids' => [$genres['horror']->id],
            ],
            [
                'attributes' => [
                    'name' => 'Momma Says Read',
                    'slug' => 'momma-says-read',
                    'price' => '25.00',
                    'duration_days' => 1,
                    'description' => "Monday-only Children's book showcase curated for parents, educators, and young readers.",
                    'active' => true,
                    'all_genres' => false,
                    'requires_free_book' => false,
                    'allowed_weekdays' => [1],
                    'cooldown_days' => 30,
                ],
                'genre_ids' => [$genres['childrens']->id],
            ],
            [
                'attributes' => [
                    'name' => 'Perma Free',
                    'slug' => 'perma-free',
                    'price' => '15.00',
                    'duration_days' => 1,
                    'description' => 'Tuesday-only showcase for permanently free ($0.00) titles across all genres.',
                    'active' => true,
                    'all_genres' => true,
                    'requires_free_book' => true,
                    'allowed_weekdays' => [2],
                    'cooldown_days' => 30,
                ],
                'genre_ids' => [],
            ],
        ];

        $plans = [];
        foreach ($definitions as $definition) {
            $planData = $definition['attributes'];
            $plan = PromotionPlan::updateOrCreate(
                ['slug' => $planData['slug']],
                $planData
            );
            $plan->genres()->sync($definition['genre_ids']);
            $plans[$planData['slug']] = $plan;
        }

        return $plans;
    }

    /**
     * @param  array<string, Genre>  $genres
     * @return list<Book>
     */
    private function seedBooks(User $elena, User $marcus, array $genres): array
    {
        $catalog = [
            [
                'author' => $elena,
                'genre' => $genres['romance'],
                'title' => 'The Quiet Cartographer',
                'description' => 'An intimate literary mystery following an archivist who discovers an unmapped coastal town tucked inside nineteenth-century maritime ledgers.',
                'price' => '14.99',
                'cover_image' => 'covers/seed-book-1.png',
                'palette' => ['bg' => [30, 41, 59], 'accent' => [59, 73, 155]],
            ],
            [
                'author' => $elena,
                'genre' => $genres['non-fiction'],
                'title' => 'Glasshouse Almanac',
                'description' => 'Seasonal essays and botanical field notes on restoring forgotten winter conservatories across northern river towns.',
                'price' => '12.50',
                'cover_image' => 'covers/seed-book-2.png',
                'palette' => ['bg' => [20, 83, 45], 'accent' => [5, 150, 105]],
            ],
            [
                'author' => $elena,
                'genre' => $genres['childrens'],
                'title' => 'Letters from Meridian Station',
                'description' => 'Two telegraph operators separated by an alpine pass exchange coded dispatches over one pivotal winter.',
                'price' => '11.99',
                'cover_image' => 'covers/seed-book-3.png',
                'palette' => ['bg' => [49, 46, 129], 'accent' => [59, 73, 155]],
            ],
            [
                'author' => $marcus,
                'genre' => $genres['horror'],
                'title' => 'Ledger of Salt and Tide',
                'description' => 'A sweeping maritime thriller tracking a salvage crew racing against shifting currents to recover a lost merchant manifest.',
                'price' => '16.99',
                'cover_image' => 'covers/seed-book-4.png',
                'palette' => ['bg' => [15, 23, 42], 'accent' => [14, 116, 144]],
            ],
            [
                'author' => $marcus,
                'genre' => $genres['fantasy'],
                'title' => 'Clockwork at Copper Hill',
                'description' => 'A horologist returns to his family foundry to repair an astronomical tower clock before the solstice eclipse.',
                'price' => '13.49',
                'cover_image' => 'covers/seed-book-5.png',
                'palette' => ['bg' => [120, 53, 15], 'accent' => [217, 119, 6]],
            ],
            [
                'author' => $marcus,
                'genre' => $genres['literary-fiction'],
                'title' => 'Notes on Small Harbors',
                'description' => 'Short fiction set along working docks, ferry landings, and late-night bookshops where travelers cross paths.',
                'price' => '0.00',
                'cover_image' => 'covers/seed-book-6.png',
                'palette' => ['bg' => [17, 24, 39], 'accent' => [15, 118, 110]],
            ],
        ];

        $books = [];
        foreach ($catalog as $entry) {
            $this->writeCoverPng(
                path: $entry['cover_image'],
                title: $entry['title'],
                authorName: $entry['author']->name,
                bgRgb: $entry['palette']['bg'],
                accentRgb: $entry['palette']['accent'],
            );

            $books[] = Book::updateOrCreate(
                [
                    'user_id' => $entry['author']->id,
                    'title' => $entry['title'],
                ],
                [
                    'genre_id' => $entry['genre']->id,
                    'description' => $entry['description'],
                    'cover_image' => $entry['cover_image'],
                    'price' => $entry['price'],
                    'status' => Book::STATUS_PUBLISHED,
                ]
            );
        }

        return $books;
    }

    /**
     * @param  list<Book>  $books
     * @param  array<string, PromotionPlan>  $plans
     */
    private function seedActivePromotions(array $books, array $plans): void
    {
        $today = CarbonImmutable::today();

        $romancePlan = $plans['pillowtalkbooks'];
        $horrorPlan = $plans['13-horror-street'];

        $seedOrders = [
            [
                'stripe_payment_intent_id' => 'pi_seed_bookboost_001',
                'book' => $books[0],
                'plan' => $romancePlan,
                'paid_at' => now()->subHours(2),
            ],
            [
                'stripe_payment_intent_id' => 'pi_seed_bookboost_002',
                'book' => $books[3],
                'plan' => $horrorPlan,
                'paid_at' => now()->subHour(),
            ],
        ];

        foreach ($seedOrders as $seedOrder) {
            /** @var Book $book */
            $book = $seedOrder['book'];
            /** @var PromotionPlan $plan */
            $plan = $seedOrder['plan'];

            PromotionOrder::updateOrCreate(
                ['stripe_payment_intent_id' => $seedOrder['stripe_payment_intent_id']],
                [
                    'user_id' => $book->user_id,
                    'book_id' => $book->id,
                    'plan_id' => $plan->id,
                    'promotion_date' => $today,
                    'promotion_ends_at' => $today->addDays($plan->duration_days),
                    'amount' => $plan->price,
                    'status' => PromotionOrder::STATUS_PAID,
                    'paid_at' => $seedOrder['paid_at'],
                ]
            );
        }
    }

    /**
     * Generate a crisp 2:3 editorial cover PNG on the private local disk.
     *
     * @param  array{int, int, int}  $bgRgb
     * @param  array{int, int, int}  $accentRgb
     */
    private function writeCoverPng(
        string $path,
        string $title,
        string $authorName,
        array $bgRgb,
        array $accentRgb,
    ): void {
        $width = 400;
        $height = 600;
        $image = imagecreatetruecolor($width, $height);

        $bg = imagecolorallocate($image, $bgRgb[0], $bgRgb[1], $bgRgb[2]);
        $accent = imagecolorallocate($image, $accentRgb[0], $accentRgb[1], $accentRgb[2]);
        $paper = imagecolorallocate($image, 248, 250, 252);
        $muted = imagecolorallocate($image, 203, 213, 225);

        imagefill($image, 0, 0, $bg);
        imagefilledrectangle($image, 0, 0, 24, $height, $accent);
        imagerectangle($image, 44, 48, $width - 36, $height - 48, $muted);
        imagefilledrectangle($image, 64, 150, 140, 154, $accent);

        $wrappedTitle = wordwrap($title, 22, "\n");
        $y = 180;
        foreach (explode("\n", $wrappedTitle) as $line) {
            imagestring($image, 5, 64, $y, $line, $paper);
            $y += 28;
        }

        imagestring($image, 4, 64, $height - 96, strtoupper($authorName), $muted);
        imagestring($image, 2, 64, 72, 'BOOKBOOST EDITION', $muted);

        ob_start();
        imagepng($image);
        $pngBytes = ob_get_clean();
        imagedestroy($image);

        if ($pngBytes !== false) {
            Storage::disk('local')->put($path, $pngBytes);
        }
    }
}
