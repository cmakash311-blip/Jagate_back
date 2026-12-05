<?php

namespace Tests\Feature\Communication;

use App\Models\User;
use App\Modules\Communication\Models\Complaint;
use App\Modules\Communication\Models\DiscussionThread;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class HelpdeskAndCommunicationTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_complaint_lifecycle_internal_notes_sla_escalation_and_targeted_communication(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('COMM1', 'admin@comm1.in');

        $bldgA = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Tower A',
            'code' => 'A',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $bldgB = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Tower B',
            'code' => 'B',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $flatA = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldgA->id,
            'flat_number' => 'A-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        $flatB = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldgB->id,
            'flat_number' => 'B-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'tenant_occupied',
            'ownership_type' => 'freehold',
        ]);

        $ownerA = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'Owner A',
                'email' => 'ownera@comm1.in',
                'phone' => '9876570001',
                'role_slug' => 'resident',
            ])->assertCreated()->json('data.user_id')
        );
        Resident::create([
            'society_id' => $soc['society']->id,
            'user_id' => $ownerA->id,
            'flat_id' => $flatA->id,
            'resident_type' => 'owner',
            'name' => 'Owner A',
            'mobile' => '+919876570001',
            'verification_status' => 'verified',
            'account_status' => 'active',
        ]);

        $tenantB = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'Tenant B',
                'email' => 'tenantb@comm1.in',
                'phone' => '9876570002',
                'role_slug' => 'tenant',
            ])->assertCreated()->json('data.user_id')
        );
        Resident::create([
            'society_id' => $soc['society']->id,
            'user_id' => $tenantB->id,
            'flat_id' => $flatB->id,
            'resident_type' => 'tenant',
            'name' => 'Tenant B',
            'mobile' => '+919876570002',
            'verification_status' => 'verified',
            'account_status' => 'active',
        ]);

        $plumber = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'Maintenance Plumber',
                'email' => 'plumber@comm1.in',
                'phone' => '9876570003',
                'role_slug' => 'maintenance_staff',
            ])->assertCreated()->json('data.user_id')
        );

        // Owner A raises plumbing complaint
        $tktId = $this->actingAs($ownerA)->postJson('/api/v1/society/complaints', [
            'flat_id' => $flatA->id,
            'category' => 'plumbing',
            'priority' => 'urgent',
            'title' => 'Kitchen pipe leak',
            'description' => 'Water leaking beneath sink trap.',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->json('data.id');

        // Admin assigns to plumber + posts internal comment + public comment
        $this->actingAs($soc['admin'])->postJson("/api/v1/society/complaints/{$tktId}/assign", [
            'assigned_to_user_id' => $plumber->id,
        ])->assertOk()->assertJsonPath('data.status', 'assigned');

        $this->actingAs($soc['admin'])->postJson("/api/v1/society/complaints/{$tktId}/comments", [
            'body' => 'Internal: Check valve stock in store room.',
            'is_internal' => true,
        ])->assertCreated();

        $this->actingAs($soc['admin'])->postJson("/api/v1/society/complaints/{$tktId}/comments", [
            'body' => 'Plumber dispatched to your flat.',
            'is_internal' => false,
        ])->assertCreated();

        // Owner A CANNOT see internal comments, only public comment
        $this->actingAs($ownerA)->getJson("/api/v1/society/complaints/{$tktId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.complaint.comments')
            ->assertJsonPath('data.complaint.comments.0.body', 'Plumber dispatched to your flat.');

        // Overdue SLA escalation test
        Complaint::withoutGlobalScope('society')->where('id', $tktId)
            ->update(['sla_due_at' => now()->subHour()]);

        $this->actingAs($soc['admin'])->postJson('/api/v1/society/complaints/escalate-overdue')
            ->assertOk()
            ->assertJsonPath('data.escalated_count', 1);

        // Plumber resolves & Owner A closes with rating
        $this->actingAs($plumber)->postJson("/api/v1/society/complaints/{$tktId}/status", [
            'status' => 'resolved',
            'resolution_notes' => 'Replaced elbow fitting',
        ])->assertOk()->assertJsonPath('data.status', 'resolved');

        $this->actingAs($ownerA)->postJson("/api/v1/society/complaints/{$tktId}/status", [
            'status' => 'closed',
            'resident_rating' => 5,
        ])->assertOk()->assertJsonPath('data.resident_rating', 5);

        // Targeted notices: Building A notice visible to Owner A, NOT visible to Tenant B (Building B)
        $noticeAId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/notices', [
            'title' => 'Tower A Water Tank Cleaning',
            'content' => 'Water supply shut 2pm-4pm in Tower A.',
            'target_scope' => 'building',
            'target_building_id' => $bldgA->id,
        ])->assertCreated()->json('data.id');

        $this->actingAs($ownerA)->getJson('/api/v1/society/notices')
            ->assertOk()->assertJsonCount(1, 'data.notices');

        $this->actingAs($tenantB)->getJson('/api/v1/society/notices')
            ->assertOk()->assertJsonCount(0, 'data.notices');

        $this->actingAs($ownerA)->postJson("/api/v1/society/notices/{$noticeAId}/acknowledge")
            ->assertOk();

        // Owners-only Poll blocks Tenant B, allows single vote from Owner A
        $pollRes = $this->actingAs($soc['admin'])->postJson('/api/v1/society/polls', [
            'question' => 'Approve solar rooftop installation?',
            'eligible_voters' => 'owners_only',
            'options' => ['Yes, Approve', 'No'],
        ])->assertCreated();
        $pollId = $pollRes->json('data.id');
        $opt1Id = $pollRes->json('data.options.0.id');

        $this->actingAs($tenantB)->postJson("/api/v1/society/polls/{$pollId}/vote", ['option_id' => $opt1Id])
            ->assertStatus(403)
            ->assertJsonPath('code', 'POLL_OWNERS_ONLY');

        $this->actingAs($ownerA)->postJson("/api/v1/society/polls/{$pollId}/vote", ['option_id' => $opt1Id])
            ->assertOk()
            ->assertJsonPath('data.options.0.votes_count', 1);

        $this->actingAs($ownerA)->postJson("/api/v1/society/polls/{$pollId}/vote", ['option_id' => $opt1Id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ALREADY_VOTED');

        // Discussion thread & locked guard
        $threadId = $this->actingAs($ownerA)->postJson('/api/v1/society/discussions', [
            'title' => 'Diwali Cultural Night',
            'channel' => 'events',
            'body' => 'Let us collect volunteer names.',
        ])->assertCreated()->json('data.id');

        $this->actingAs($tenantB)->postJson("/api/v1/society/discussions/{$threadId}/posts", [
            'body' => 'Count me in!',
        ])->assertCreated();

        DiscussionThread::withoutGlobalScope('society')->where('id', $threadId)->update(['is_locked' => true]);
        $this->actingAs($ownerA)->postJson("/api/v1/society/discussions/{$threadId}/posts", [
            'body' => 'Locked reply',
        ])->assertStatus(422)->assertJsonPath('code', 'THREAD_LOCKED');
    }

    public function test_cross_society_tenant_isolation_for_helpdesk_and_communication(): void
    {
        $socA = $this->createOperationalSocietyWithAdmin('CMPA', 'admin@cmpa.in');
        $socB = $this->createOperationalSocietyWithAdmin('CMPB', 'admin@cmpb.in');

        $tktBId = $this->actingAs($socB['admin'])->postJson('/api/v1/society/complaints', [
            'category' => 'lift',
            'title' => 'Secret B Lift',
            'description' => 'Lobby lift stopped.',
        ])->assertCreated()->json('data.id');

        $pollBId = $this->actingAs($socB['admin'])->postJson('/api/v1/society/polls', [
            'question' => 'B Internal Poll?',
            'options' => ['Yes', 'No'],
        ])->assertCreated()->json('data.id');

        $this->actingAs($socA['admin'])->getJson('/api/v1/society/complaints')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($socA['admin'])->getJson("/api/v1/society/complaints/{$tktBId}")->assertStatus(404);
        $this->actingAs($socA['admin'])->postJson("/api/v1/society/polls/{$pollBId}/close")->assertStatus(404);
    }
}
