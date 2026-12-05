<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class CommunityEventsMarketplaceTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_community_feed_moderation_events_rsvp_capacity_marketplace_and_isolation(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('COM10', 'admin@com10.in');
        $headers = ['X-Society-ID' => (string) $soc['society']->id];
        $adminToken = $soc['admin']->createToken('soc-admin')->plainTextToken;

        $res1Id = $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/users', [
                'name' => 'Rohan Kapoor',
                'email' => 'rohan@com10.in',
                'phone' => '+919820112233',
                'password' => 'SecretPass@123',
                'role_slug' => 'resident',
            ])->assertCreated()->json('data.user.id');

        $res2Id = $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/users', [
                'name' => 'Neha Verma',
                'email' => 'neha@com10.in',
                'phone' => '+919820112244',
                'password' => 'SecretPass@123',
                'role_slug' => 'resident',
            ])->assertCreated()->json('data.user.id');

        $this->app['auth']->forgetGuards();
        $res1Token = User::findOrFail($res1Id)->createToken('res1')->plainTextToken;
        $res2Token = User::findOrFail($res2Id)->createToken('res2')->plainTextToken;

        // 1. Community Feed: publish, like, comment, and moderator gating
        $postId = $this->withToken($res1Token)->withHeaders($headers)
            ->postJson('/api/v1/society/community/posts', [
                'category' => 'appreciation',
                'title' => 'Solar rooftop savings report',
                'content' => 'Common area bill dropped 18% this quarter.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.moderation_status', 'approved')
            ->json('data.id');

        $this->withToken($res2Token)->withHeaders($headers)
            ->postJson("/api/v1/society/community/posts/{$postId}/like")
            ->assertOk()
            ->assertJsonPath('data.liked', true)
            ->assertJsonPath('data.likes_count', 1);

        $this->withToken($res2Token)->withHeaders($headers)
            ->postJson("/api/v1/society/community/posts/{$postId}/comments", ['body' => 'Great news!'])
            ->assertCreated();

        // Resident cannot moderate posts (403)
        $this->withToken($res2Token)->withHeaders($headers)
            ->postJson("/api/v1/society/community/posts/{$postId}/moderate", ['moderation_status' => 'rejected'])
            ->assertStatus(403);

        // Moderator rejects post -> hidden from resident feed and reactions blocked
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson("/api/v1/society/community/posts/{$postId}/moderate", ['moderation_status' => 'rejected'])
            ->assertOk()
            ->assertJsonPath('data.moderation_status', 'rejected');

        $this->app['auth']->forgetGuards();
        $this->withToken($res2Token)->withHeaders($headers)
            ->getJson('/api/v1/society/community/posts')
            ->assertOk()
            ->assertJsonCount(0, 'data.posts');

        // 2. Society Event + RSVP Capacity Guard + Event Expense
        $this->app['auth']->forgetGuards();
        $eventId = $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/community/events', [
                'title' => 'Diwali Cultural Night',
                'category' => 'festival',
                'venue' => 'Clubhouse Lawn',
                'starts_at' => now()->addDays(10)->toIso8601String(),
                'budget' => 50000.00,
                'max_attendees' => 2,
            ])
            ->assertCreated()
            ->assertJsonPath('data.budget_paise', 5000000)
            ->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->withToken($res1Token)->withHeaders($headers)
            ->postJson("/api/v1/society/community/events/{$eventId}/rsvp", [
                'response' => 'going',
                'guests_count' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.rsvp_count', 2);

        $this->app['auth']->forgetGuards();
        $this->withToken($res2Token)->withHeaders($headers)
            ->postJson("/api/v1/society/community/events/{$eventId}/rsvp", [
                'response' => 'going',
                'guests_count' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'EVENT_FULL');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson("/api/v1/society/community/events/{$eventId}/expenses", [
                'title' => 'Stage lighting & sound',
                'amount' => 12500.50,
                'spent_on' => now()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.event.actual_expense_paise', 1250050);

        // 3. Marketplace Listing + Ownership Guard + Phone Masking
        $this->app['auth']->forgetGuards();
        $listingId = $this->withToken($res1Token)->withHeaders($headers)
            ->postJson('/api/v1/society/community/marketplace', [
                'listing_type' => 'sell',
                'category' => 'furniture',
                'title' => 'Teakwood 4-Seater Dining Table',
                'description' => 'Solid wood table in excellent condition.',
                'price' => 9500.00,
            ])
            ->assertCreated()
            ->assertJsonPath('data.price_paise', 950000)
            ->assertJsonPath('data.contact_phone_masked', '*********2233')
            ->json('data.id');

        // Another resident cannot mark seller's item sold
        $this->app['auth']->forgetGuards();
        $this->withToken($res2Token)->withHeaders($headers)
            ->patchJson("/api/v1/society/community/marketplace/{$listingId}", ['status' => 'sold'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN_LISTING_ACTION');

        // Seller marks item sold
        $this->app['auth']->forgetGuards();
        $this->withToken($res1Token)->withHeaders($headers)
            ->patchJson("/api/v1/society/community/marketplace/{$listingId}", ['status' => 'sold'])
            ->assertOk()
            ->assertJsonPath('data.status', 'sold');

        // 4. Local Service Providers + Verification
        $providerId = $this->withToken($res1Token)->withHeaders($headers)
            ->postJson('/api/v1/society/community/service-providers', [
                'name' => 'Sharma AC & Refrigeration',
                'category' => 'ac_repair',
                'phone' => '9820112299',
            ])
            ->assertCreated()
            ->assertJsonPath('data.phone', '+919820112299')
            ->assertJsonPath('data.is_verified_by_society', false)
            ->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson("/api/v1/society/community/service-providers/{$providerId}/verify", ['is_verified_by_society' => true])
            ->assertOk()
            ->assertJsonPath('data.is_verified_by_society', true);

        // 5. Cross-Tenant Isolation: Society B cannot access Society A records
        $socB = $this->createOperationalSocietyWithAdmin('COM20', 'admin@com20.in');
        $this->app['auth']->forgetGuards();
        $tokenB = $socB['admin']->createToken('soc-b')->plainTextToken;

        $this->withToken($tokenB)
            ->withHeaders(['X-Society-ID' => (string) $socB['society']->id])
            ->postJson("/api/v1/society/community/events/{$eventId}/rsvp", ['response' => 'going'])
            ->assertStatus(404);
    }
}
