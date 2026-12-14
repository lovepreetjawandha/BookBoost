<?php

namespace Database\Seeders;

use App\Models\Book;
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

        $plans = $this->seedPromotionPlans();
        $books = $this->seedBooks($elena, $marcus);

        $this->seedActivePromotions($books, $plans);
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
     * @return array<string, PromotionPlan>
     */
    private function seedPromotionPlans(): array
    {
        $definitions = [
            [
                'name' => 'Daily Feature Boost',
                'slug' => 'daily-feature-boost',
                'price' => '19.00',
                'duration_days' => 1,
                'description' => 'Highlighted placement in the daily reader digest and homepage featured row.',
                'active' => true,
            ],
            [
                'name' => 'Weekend Spotlight',
                'slug' => 'weekend-spotlight',
                'price' => '49.00',
                'duration_days' => 3,
                'description' => 'Three-day homepage spotlight plus priority placement on the Books directory.',
                'active' => true,
            ],
            [
                'name' => 'Newsletter Takeover',
                'slug' => 'newsletter-takeover',
                'price' => '99.00',
                'duration_days' => 7,
                'description' => 'Dedicated header slot in the subscriber newsletter and 7-day featured badge.',
                'active' => true,
            ],
            [
                'name' => 'Full Launch Stack',
                'slug' => 'full-launch-stack',
                'price' => '199.00',
                'duration_days' => 14,
                'description' => 'Fourteen-day multi-channel showcase across homepage, catalog spotlight, and newsletter.',
                'active' => true,
            ],
        ];

        $plans = [];
        foreach ($definitions as $planData) {
            $plans[$planData['slug']] = PromotionPlan::updateOrCreate(
                ['slug' => $planData['slug']],
                $planData
            );
        }

        return $plans;
    }

    /**
     * @return list<Book>
     */
    private function seedBooks(User $elena, User $marcus): array
    {
        $catalog = [
            [
                'author' => $elena,
                'title' => 'The Quiet Cartographer',
                'description' => 'An intimate literary mystery following an archivist who discovers an unmapped coastal town tucked inside nineteenth-century maritime ledgers.',
                'price' => '14.99',
                'cover_image' => 'covers/seed-book-1.png',
                'palette' => ['bg' => [30, 41, 59], 'accent' => [59, 73, 155]],
            ],
            [
                'author' => $elena,
                'title' => 'Glasshouse Almanac',
                'description' => 'Seasonal essays and botanical field notes on restoring forgotten winter conservatories across northern river towns.',
                'price' => '12.50',
                'cover_image' => 'covers/seed-book-2.png',
                'palette' => ['bg' => [20, 83, 45], 'accent' => [5, 150, 105]],
            ],
            [
                'author' => $elena,
                'title' => 'Letters from Meridian Station',
                'description' => 'Two telegraph operators separated by an alpine pass exchange coded dispatches over one pivotal winter.',
                'price' => '11.99',
                'cover_image' => 'covers/seed-book-3.png',
                'palette' => ['bg' => [49, 46, 129], 'accent' => [59, 73, 155]],
            ],
            [
                'author' => $marcus,
                'title' => 'Ledger of Salt and Tide',
                'description' => 'A sweeping maritime thriller tracking a salvage crew racing against shifting currents to recover a lost merchant manifest.',
                'price' => '16.99',
                'cover_image' => 'covers/seed-book-4.png',
                'palette' => ['bg' => [15, 23, 42], 'accent' => [14, 116, 144]],
            ],
            [
                'author' => $marcus,
                'title' => 'Clockwork at Copper Hill',
                'description' => 'A horologist returns to his family foundry to repair an astronomical tower clock before the solstice eclipse.',
                'price' => '13.49',
                'cover_image' => 'covers/seed-book-5.png',
                'palette' => ['bg' => [120, 53, 15], 'accent' => [217, 119, 6]],
            ],
            [
                'author' => $marcus,
                'title' => 'Notes on Small Harbors',
                'description' => 'Short fiction set along working docks, ferry landings, and late-night bookshops where travelers cross paths.',
                'price' => '9.99',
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

        $weekendPlan = $plans['weekend-spotlight'];
        $launchPlan = $plans['full-launch-stack'];

        $seedOrders = [
            [
                'stripe_payment_intent_id' => 'pi_seed_bookboost_001',
                'book' => $books[0],
                'plan' => $weekendPlan,
                'paid_at' => now()->subHours(2),
            ],
            [
                'stripe_payment_intent_id' => 'pi_seed_bookboost_002',
                'book' => $books[3],
                'plan' => $launchPlan,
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
