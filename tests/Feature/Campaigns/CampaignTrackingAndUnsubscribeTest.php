<?php

use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\Genre;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('services.brevo.webhook_secret', 'test_brevo_webhook_secret');
});

function createTrackingFixture(array $subscriberOverrides = [], array $deliveryOverrides = []): array
{
    $subscriber = NewsletterSubscriber::create(array_merge([
        'email' => 'johndoe.'.Str::random(6).'@example.com',
        'subscribed_at' => now()->subDays(3),
    ], $subscriberOverrides));

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_COMPLETED,
        'subject' => 'Today\'s Featured Reads on BookBoost',
        'rendered_html' => '<p>Featured reads</p>',
        'rendered_text' => 'Featured reads',
        'total_eligible' => 1,
        'sent_count' => 1,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
    ]);

    $delivery = DailyCampaignDelivery::create(array_merge([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'brevo_message_id' => '<msg-'.Str::random(12).'@smtp-relay.mailin.fr>',
        'attempts' => 1,
        'sent_at' => now()->subMinutes(45),
    ], $deliveryOverrides));

    return [$campaign->fresh(), $delivery->fresh(), $subscriber->fresh()];
}

test('open tracking pixel returns valid 43-byte GIF with no-store headers and increments opened_count only once', function () {
    [$campaign, $delivery] = createTrackingFixture();

    $firstResponse = $this->get("/api/public/campaigns/track/open/{$delivery->public_token}");

    $firstResponse->assertStatus(200)
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($firstResponse->headers->get('Content-Type'))->toContain('image/gif');

    $cacheControl = (string) $firstResponse->headers->get('Cache-Control');
    expect($cacheControl)
        ->toContain('no-store')
        ->toContain('no-cache')
        ->toContain('must-revalidate')
        ->toContain('private');

    $binary = $firstResponse->getContent();
    expect(strlen($binary))->toBe(43)
        ->and(substr($binary, 0, 6))->toBe('GIF89a')
        ->and(getimagesizefromstring($binary))->toBeArray();

    $delivery->refresh();
    $campaign->refresh();
    $originalOpenedAt = $delivery->opened_at;

    expect($originalOpenedAt)->not->toBeNull()
        ->and($delivery->open_count)->toBe(1)
        ->and($campaign->opened_count)->toBe(1);

    $this->travel(5)->minutes();

    $secondResponse = $this->get("/api/public/campaigns/track/open/{$delivery->public_token}");
    $secondResponse->assertStatus(200);

    $delivery->refresh();
    $campaign->refresh();

    expect($delivery->opened_at?->toIso8601String())->toBe($originalOpenedAt?->toIso8601String())
        ->and($delivery->open_count)->toBe(2)
        ->and($campaign->opened_count)->toBe(1);
});

test('open tracking pixel safely returns 43-byte GIF for unknown or malformed tokens without errors', function () {
    $unknownToken = Str::random(24);

    foreach ([$unknownToken, 'invalid-token', '1'] as $token) {
        $response = $this->get("/api/public/campaigns/track/open/{$token}");

        $response->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->headers->get('Content-Type'))->toContain('image/gif')
            ->and(strlen($response->getContent()))->toBe(43)
            ->and(substr($response->getContent(), 0, 6))->toBe('GIF89a');
    }
});

test('click tracking sets clicked_at, backfills opened_at once, increments counters once, and redirects to allowlisted targets', function () {
    $author = User::factory()->create(['role' => User::ROLE_AUTHOR]);
    $genre = Genre::query()->first() ?? Genre::create([
        'name' => 'Tracking Genre '.uniqid(),
        'slug' => 'tracking-genre-'.uniqid(),
        'active' => true,
    ]);
    $book = Book::create([
        'user_id' => $author->id,
        'genre_id' => $genre->id,
        'title' => 'Tracked Book',
        'description' => 'Book for click tracking test.',
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    [$campaign, $delivery] = createTrackingFixture();

    $firstClick = $this->get("/api/public/campaigns/track/click/{$delivery->public_token}?target=/books/{$book->public_token}");
    $firstClick->assertRedirect("/books/{$book->public_token}?bb_dt={$delivery->public_token}");

    $delivery->refresh();
    $campaign->refresh();
    $originalOpenedAt = $delivery->opened_at;
    $originalClickedAt = $delivery->clicked_at;

    expect($originalOpenedAt)->not->toBeNull()
        ->and($originalClickedAt)->not->toBeNull()
        ->and($delivery->click_count)->toBe(1)
        ->and($campaign->opened_count)->toBe(1)
        ->and($campaign->clicked_count)->toBe(1);

    $this->travel(3)->minutes();

    $secondClick = $this->get("/api/public/campaigns/track/click/{$delivery->public_token}?target=/contact");
    $secondClick->assertRedirect("/contact?bb_dt={$delivery->public_token}");

    $delivery->refresh();
    $campaign->refresh();

    expect($delivery->opened_at?->toIso8601String())->toBe($originalOpenedAt?->toIso8601String())
        ->and($delivery->clicked_at?->toIso8601String())->toBe($originalClickedAt?->toIso8601String())
        ->and($delivery->click_count)->toBe(2)
        ->and($campaign->opened_count)->toBe(1)
        ->and($campaign->clicked_count)->toBe(1);
});

test('click tracking neutralizes open redirects and non-allowlisted paths back to /books and handles unknown delivery tokens safely', function () {
    [$campaign, $delivery] = createTrackingFixture();

    $maliciousTargets = [
        'https://evil.com',
        '//evil.com',
        '/\\evil.com',
        'javascript:alert(1)',
        'data:text/html,<script>alert(1)</script>',
        '%2f%2fevil.com',
        '/admin',
        '/login',
        '/books/1',
    ];

    foreach ($maliciousTargets as $payload) {
        $response = $this->get('/api/public/campaigns/track/click/'.$delivery->public_token.'?target='.urlencode($payload));
        $response->assertRedirect("/books?bb_dt={$delivery->public_token}");
    }

    $unknownToken = Str::random(24);
    $unknownResponse = $this->get("/api/public/campaigns/track/click/{$unknownToken}?target=/contact");
    $unknownResponse->assertRedirect('/contact');
    expect((string) $unknownResponse->headers->get('Location'))->not->toContain('bb_dt=');
});

test('proceed tracking records proceeded_at idempotently and rejects malformed or unknown tokens', function () {
    [$campaign, $delivery] = createTrackingFixture();

    $first = $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => $delivery->public_token,
    ]);

    $first->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.recorded', true);

    $delivery->refresh();
    $campaign->refresh();
    $originalProceededAt = $delivery->proceeded_at;

    expect($originalProceededAt)->not->toBeNull()
        ->and($delivery->opened_at)->toBeNull()
        ->and($delivery->clicked_at)->toBeNull()
        ->and($campaign->proceeded_count)->toBe(1);

    $this->travel(2)->minutes();

    $second = $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => $delivery->public_token,
    ]);

    $second->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.recorded', true);

    $delivery->refresh();
    $campaign->refresh();

    expect($delivery->proceeded_at?->toIso8601String())->toBe($originalProceededAt?->toIso8601String())
        ->and($campaign->proceeded_count)->toBe(1);

    $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => 'not-24-chars',
    ])->assertStatus(422)
        ->assertJsonPath('success', false);

    $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => Str::random(24),
    ])->assertStatus(404)
        ->assertJsonPath('success', false);
});

test('public unsubscribe GET returns masked email and POST unsubscribes subscriber and delivery idempotently', function () {
    [$campaign, $delivery, $subscriber] = createTrackingFixture([
        'email' => 'janedoe@example.com',
    ]);

    [$otherCampaign, $otherDelivery, $otherSubscriber] = createTrackingFixture([
        'email' => 'other@example.com',
    ]);

    $show = $this->getJson("/api/public/newsletter/unsubscribe/{$subscriber->unsubscribe_token}");
    $show->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.masked_email', 'j***@example.com')
        ->assertJsonPath('data.status', NewsletterSubscriber::STATUS_SUBSCRIBED)
        ->assertJsonPath('data.unsubscribed_at', null);

    $this->getJson('/api/public/newsletter/unsubscribe/'.Str::random(24))
        ->assertStatus(404)
        ->assertJsonPath('success', false);

    // Attempt with another subscriber's delivery token should not touch the other campaign
    $firstPost = $this->postJson(
        "/api/public/newsletter/unsubscribe/{$subscriber->unsubscribe_token}?delivery={$delivery->public_token}"
    );
    $firstPost->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', NewsletterSubscriber::STATUS_UNSUBSCRIBED);

    $subscriber->refresh();
    $delivery->refresh();
    $campaign->refresh();
    $originalUnsubscribedAt = $subscriber->unsubscribed_at;

    expect($subscriber->status)->toBe(NewsletterSubscriber::STATUS_UNSUBSCRIBED)
        ->and($originalUnsubscribedAt)->not->toBeNull()
        ->and($delivery->unsubscribed_at)->not->toBeNull()
        ->and($campaign->unsubscribed_count)->toBe(1);

    $this->travel(4)->minutes();

    // Repeated POST (via body delivery_token) stays idempotent
    $secondPost = $this->postJson(
        "/api/public/newsletter/unsubscribe/{$subscriber->unsubscribe_token}",
        ['delivery_token' => $delivery->public_token]
    );
    $secondPost->assertStatus(200)
        ->assertJsonPath('success', true);

    // Mismatched delivery token on another subscriber cannot increment other campaign
    $this->postJson(
        "/api/public/newsletter/unsubscribe/{$subscriber->unsubscribe_token}",
        ['delivery_token' => $otherDelivery->public_token]
    )->assertStatus(200);

    $subscriber->refresh();
    $campaign->refresh();
    $otherDelivery->refresh();
    $otherCampaign->refresh();

    expect($subscriber->unsubscribed_at?->toIso8601String())->toBe($originalUnsubscribedAt?->toIso8601String())
        ->and($campaign->unsubscribed_count)->toBe(1)
        ->and($otherDelivery->unsubscribed_at)->toBeNull()
        ->and($otherCampaign->unsubscribed_count)->toBe(0);
});

test('brevo webhook enforces secret token and fails closed when unconfigured', function () {
    [$campaign, $delivery] = createTrackingFixture();

    $payload = [
        'event' => 'opened',
        'message-id' => $delivery->brevo_message_id,
    ];

    $this->postJson('/api/webhooks/brevo', $payload)->assertStatus(401);

    $this->withHeaders(['X-BookBoost-Brevo-Token' => 'wrong-secret'])
        ->postJson('/api/webhooks/brevo', $payload)
        ->assertStatus(401);

    $this->withHeaders(['Authorization' => 'Bearer wrong-secret'])
        ->postJson('/api/webhooks/brevo', $payload)
        ->assertStatus(401);

    config()->set('services.brevo.webhook_secret', '');
    $this->withHeaders(['X-BookBoost-Brevo-Token' => 'test_brevo_webhook_secret'])
        ->postJson('/api/webhooks/brevo', $payload)
        ->assertStatus(401);

    $delivery->refresh();
    expect($delivery->opened_at)->toBeNull();
});

test('brevo webhook reconciles single and batch events, normalizes message-id, handles bounces, soft bounces, and unsubscribes', function () {
    [$campaign1, $delivery1, $subscriber1] = createTrackingFixture([], [
        'status' => DailyCampaignDelivery::STATUS_PENDING,
        'sent_at' => null,
        'brevo_message_id' => '<msg-alpha@smtp-relay.mailin.fr>',
    ]);
    $campaign1->update(['sent_count' => 0]);

    [$campaign2, $delivery2, $subscriber2] = createTrackingFixture([], [
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'brevo_message_id' => 'msg-beta@smtp-relay.mailin.fr',
    ]);

    [$campaign3, $delivery3, $subscriber3] = createTrackingFixture([], [
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'brevo_message_id' => '<msg-gamma@smtp-relay.mailin.fr>',
    ]);

    [$campaign4, $delivery4, $subscriber4] = createTrackingFixture([], [
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'brevo_message_id' => '<msg-delta@smtp-relay.mailin.fr>',
    ]);

    // Batch payload with normalized message-ids (without/with angle brackets)
    $batchPayload = [
        [
            'event' => 'delivered',
            'message-id' => 'msg-alpha@smtp-relay.mailin.fr',
        ],
        [
            'event' => 'unique_opened',
            'message-id' => 'msg-alpha@smtp-relay.mailin.fr',
        ],
        [
            'event' => 'click',
            'message-id' => '<msg-beta@smtp-relay.mailin.fr>',
        ],
        [
            'event' => 'soft_bounce',
            'message-id' => '<msg-gamma@smtp-relay.mailin.fr>',
            'reason' => 'Mailbox temporarily full',
        ],
        [
            'event' => 'hard_bounce',
            'message-id' => 'msg-delta@smtp-relay.mailin.fr',
            'reason' => '550 5.1.1 User unknown',
        ],
    ];

    $this->withHeaders(['X-BookBoost-Brevo-Token' => 'test_brevo_webhook_secret'])
        ->postJson('/api/webhooks/brevo', $batchPayload)
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    $delivery1->refresh();
    $campaign1->refresh();
    expect($delivery1->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
        ->and($delivery1->sent_at)->not->toBeNull()
        ->and($delivery1->opened_at)->not->toBeNull()
        ->and($delivery1->open_count)->toBe(1)
        ->and($campaign1->sent_count)->toBe(1)
        ->and($campaign1->opened_count)->toBe(1);

    $delivery2->refresh();
    $campaign2->refresh();
    expect($delivery2->clicked_at)->not->toBeNull()
        ->and($delivery2->opened_at)->not->toBeNull()
        ->and($delivery2->click_count)->toBe(1)
        ->and($campaign2->opened_count)->toBe(1)
        ->and($campaign2->clicked_count)->toBe(1);

    $delivery3->refresh();
    $subscriber3->refresh();
    expect($delivery3->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
        ->and($delivery3->error_message)->toContain('Mailbox temporarily full')
        ->and($subscriber3->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED);

    $delivery4->refresh();
    $subscriber4->refresh();
    $campaign4->refresh();
    expect($delivery4->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($delivery4->failed_at)->not->toBeNull()
        ->and($delivery4->bounced_at)->not->toBeNull()
        ->and($delivery4->error_message)->toContain('550 5.1.1 User unknown')
        ->and($subscriber4->status)->toBe(NewsletterSubscriber::STATUS_BOUNCED)
        ->and($subscriber4->bounced_at)->not->toBeNull()
        ->and($campaign4->sent_count)->toBe(0)
        ->and($campaign4->failed_count)->toBe(1)
        ->and($campaign4->bounced_count)->toBe(1);

    // Single event via Bearer auth: unsubscribed
    $this->withHeaders(['Authorization' => 'Bearer test_brevo_webhook_secret'])
        ->postJson('/api/webhooks/brevo', [
            'event' => 'unsubscribed',
            'message-id' => '<msg-gamma@smtp-relay.mailin.fr>',
        ])
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    $delivery3->refresh();
    $subscriber3->refresh();
    $campaign3->refresh();

    expect($delivery3->unsubscribed_at)->not->toBeNull()
        ->and($subscriber3->status)->toBe(NewsletterSubscriber::STATUS_UNSUBSCRIBED)
        ->and($subscriber3->unsubscribed_at)->not->toBeNull()
        ->and($campaign3->unsubscribed_count)->toBe(1);

    // Query token auth + idempotent duplicate delivered/hard_bounce + spam event
    [$campaign5, $delivery5, $subscriber5] = createTrackingFixture([], [
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'brevo_message_id' => '<msg-epsilon@smtp-relay.mailin.fr>',
    ]);

    $this->postJson('/api/webhooks/brevo?token=test_brevo_webhook_secret', [
        [
            'event' => 'delivered',
            'message-id' => '<msg-epsilon@smtp-relay.mailin.fr>',
        ],
        [
            'event' => 'spam',
            'message-id' => '<msg-epsilon@smtp-relay.mailin.fr>',
            'reason' => 'Spam complaint',
        ],
        [
            'event' => 'spam',
            'message-id' => '<msg-epsilon@smtp-relay.mailin.fr>',
            'reason' => 'Spam complaint duplicate',
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.processed', 3);

    $delivery5->refresh();
    $subscriber5->refresh();
    $campaign5->refresh();

    expect($delivery5->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($delivery5->bounced_at)->not->toBeNull()
        ->and($subscriber5->status)->toBe(NewsletterSubscriber::STATUS_BOUNCED)
        ->and($campaign5->sent_count)->toBe(0)
        ->and($campaign5->failed_count)->toBe(1)
        ->and($campaign5->bounced_count)->toBe(1);
});
