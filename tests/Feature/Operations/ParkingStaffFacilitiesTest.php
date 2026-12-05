<?php

namespace Tests\Feature\Operations;

use App\Models\User;
use App\Modules\Gatekeeper\Models\DomesticWorker;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class ParkingStaffFacilitiesTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_parking_allocation_conflicts_staff_attendance_leave_and_facility_bookings(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('OPS1', 'admin@ops1.in');
        $headersAdmin = ['X-Society-ID' => (string) $soc['society']->id];

        $building = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Emerald Tower',
            'code' => 'E',
            'type' => 'tower',
            'total_floors' => 5,
            'is_active' => true,
        ]);

        $flat = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $building->id,
            'flat_number' => 'E-301',
            'flat_type' => '3BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        $otherFlat = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $building->id,
            'flat_number' => 'E-302',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        // Create resident user linked to E-301 and a staff user linked to maintenance_staff
        $residentUserId = $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/users', [
                'name' => 'Aarav Mehta',
                'email' => 'aarav@ops1.in',
                'phone' => '+919820011223',
                'password' => 'SecretPass@123',
                'role_slug' => 'resident',
            ])
            ->assertCreated()
            ->json('data.user.id');

        $residentUser = User::findOrFail($residentUserId);
        Resident::create([
            'society_id' => $soc['society']->id,
            'flat_id' => $flat->id,
            'user_id' => $residentUser->id,
            'resident_type' => 'owner',
            'name' => 'Aarav Mehta',
            'mobile' => '+919820011223',
            'email' => 'aarav@ops1.in',
            'verification_status' => 'verified',
            'account_status' => 'active',
        ]);

        $staffUserId = $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/users', [
                'name' => 'Mahesh Electrician',
                'email' => 'mahesh@ops1.in',
                'phone' => '+919820011224',
                'password' => 'SecretPass@123',
                'role_slug' => 'maintenance_staff',
            ])
            ->assertCreated()
            ->json('data.user.id');

        $staffUser = User::findOrFail($staffUserId);

        // 1. Parking Slot Creation, Allocation, Double-Allocation Prevention & Release
        $slotId = $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/parking/slots', [
                'building_id' => $building->id,
                'slot_code' => 'B1-01',
                'slot_type' => 'covered',
                'vehicle_type' => 'car',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'available')
            ->json('data.id');

        $allocationId = $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/parking/slots/{$slotId}/allocate", [
                'flat_id' => $flat->id,
                'allocation_type' => 'permanent',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->json('data.id');

        // Double allocation must fail with SLOT_ALREADY_ALLOCATED
        $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/parking/slots/{$slotId}/allocate", [
                'flat_id' => $otherFlat->id,
                'allocation_type' => 'permanent',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SLOT_ALREADY_ALLOCATED');

        // Release returns slot to available
        $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/parking/allocations/{$allocationId}/release")
            ->assertOk()
            ->assertJsonPath('data.status', 'released')
            ->assertJsonPath('data.slot.status', 'available');

        // 2. Staff Registration, Self Check-In/Out, and Non-Overlapping Leaves
        $staffId = $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/staff/members', [
                'user_id' => $staffUser->id,
                'employee_code' => 'EMP-101',
                'name' => 'Mahesh Electrician',
                'phone' => '9820011224',
                'role_type' => 'electrician',
                'shift_type' => 'morning',
                'monthly_salary' => 18500.50,
            ])
            ->assertCreated()
            ->assertJsonPath('data.monthly_salary_paise', 1850050)
            ->assertJsonPath('data.monthly_salary_inr', '18500.50')
            ->assertJsonPath('data.phone', '+919820011224')
            ->json('data.id');

        // Other unrelated employee cannot have attendance marked by Mahesh
        $otherStaffId = $this->actingAs($soc['admin'])
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/staff/members', [
                'employee_code' => 'EMP-102',
                'name' => 'Ramesh Housekeeping',
                'phone' => '+919820011225',
                'role_type' => 'housekeeping',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->app['auth']->forgetGuards();
        $staffToken = $staffUser->createToken('staff-app')->plainTextToken;

        $this->withToken($staffToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/staff/members/{$staffId}/attendance", [
                'action' => 'check_in',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'present');

        // Attempting attendance for colleague returns 403
        $this->withToken($staffToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/staff/members/{$otherStaffId}/attendance", [
                'action' => 'check_in',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'SELF_ATTENDANCE_ONLY');

        // Staff requests leave covering today
        $today = now()->toDateString();
        $leaveId = $this->withToken($staffToken)
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/staff/leaves', [
                'leave_type' => 'sick',
                'start_date' => $today,
                'end_date' => $today,
                'reason' => 'Medical checkup',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id');

        // Overlapping leave request rejected
        $this->withToken($staffToken)
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/staff/leaves', [
                'leave_type' => 'casual',
                'start_date' => $today,
                'end_date' => $today,
                'reason' => 'Duplicate overlap',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'LEAVE_OVERLAP');

        // Admin approves leave -> staff status becomes on_leave
        $this->app['auth']->forgetGuards();
        $adminToken = $soc['admin']->createToken('admin-web')->plainTextToken;
        $this->withToken($adminToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/staff/leaves/{$leaveId}/review", [
                'decision' => 'approved',
                'remarks' => 'Approved by admin',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->withToken($adminToken)
            ->withHeaders($headersAdmin)
            ->getJson('/api/v1/society/staff/members?status=on_leave')
            ->assertOk()
            ->assertJsonCount(1, 'data.staff');

        // 3. Facilities & Non-Overlapping Slot Bookings + Flat Ownership Guard
        $facilityId = $this->withToken($adminToken)
            ->withHeaders($headersAdmin)
            ->postJson('/api/v1/society/facilities', [
                'name' => 'Grand Clubhouse Hall',
                'facility_type' => 'banquet_hall',
                'capacity' => 80,
                'booking_fee' => 2500.00,
                'security_deposit' => 5000.00,
                'requires_approval' => true,
                'open_time' => '08:00',
                'close_time' => '22:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.booking_fee_paise', 250000)
            ->json('data.id');

        $this->app['auth']->forgetGuards();
        $residentToken = $residentUser->createToken('resident-app')->plainTextToken;
        $bookDate = now()->addDays(3)->toDateString();

        // Resident cannot book under another flat_id
        $this->withToken($residentToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/facilities/{$facilityId}/book", [
                'flat_id' => $otherFlat->id,
                'booking_date' => $bookDate,
                'start_time' => '18:00',
                'end_time' => '20:00',
                'guests_count' => 25,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'FLAT_ACCESS_DENIED');

        // Resident books own flat E-301 for 18:00-20:00
        $bookingId = $this->withToken($residentToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/facilities/{$facilityId}/book", [
                'flat_id' => $flat->id,
                'booking_date' => $bookDate,
                'start_time' => '18:00',
                'end_time' => '20:00',
                'guests_count' => 30,
                'purpose' => 'Family dinner',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.fee_paise', 250000)
            ->json('data.id');

        // Overlapping booking 19:00-21:00 must return 422 BOOKING_CONFLICT
        $this->withToken($residentToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/facilities/{$facilityId}/book", [
                'flat_id' => $flat->id,
                'booking_date' => $bookDate,
                'start_time' => '19:00',
                'end_time' => '21:00',
                'guests_count' => 10,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BOOKING_CONFLICT');

        // Adjacent slot 20:00-22:00 succeeds cleanly
        $this->withToken($residentToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/facilities/{$facilityId}/book", [
                'flat_id' => $flat->id,
                'booking_date' => $bookDate,
                'start_time' => '20:00',
                'end_time' => '22:00',
                'guests_count' => 10,
            ])
            ->assertCreated();

        // Resident cannot approve booking (403)
        $this->withToken($residentToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/facilities/bookings/{$bookingId}/review", [
                'decision' => 'confirmed',
            ])
            ->assertStatus(403);

        // Admin confirms booking
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->withHeaders($headersAdmin)
            ->postJson("/api/v1/society/facilities/bookings/{$bookingId}/review", [
                'decision' => 'confirmed',
                'remarks' => 'Deposit verified',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        // 4. Domestic help pass status toggle & Dashboard live Phase 8 KPIs
        $worker = DomesticWorker::create([
            'society_id' => $soc['society']->id,
            'name' => 'Sunita Devi',
            'phone' => '+919820099881',
            'category' => 'maid',
            'pass_code' => 'DH1001',
            'qr_token' => 'dh-token-1001',
            'is_active' => true,
        ]);

        $this->withToken($adminToken)
            ->withHeaders($headersAdmin)
            ->patchJson("/api/v1/society/domestic-help/{$worker->id}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->withToken($adminToken)
            ->withHeaders($headersAdmin)
            ->getJson('/api/v1/society/dashboard')
            ->assertOk()
            ->assertJsonPath('data.summary.available_parking_slots', 1);

        // 5. Cross-Tenant Isolation: Society B receives 404 on Society A resources
        $socB = $this->createOperationalSocietyWithAdmin('OPS2', 'admin@ops2.in');
        $headersB = ['X-Society-ID' => (string) $socB['society']->id];
        $this->app['auth']->forgetGuards();
        $tokenB = $socB['admin']->createToken('soc-b')->plainTextToken;

        $this->withToken($tokenB)->withHeaders($headersB)
            ->postJson("/api/v1/society/parking/slots/{$slotId}/allocate", ['allocation_type' => 'visitor'])
            ->assertStatus(404);
        $this->withToken($tokenB)->withHeaders($headersB)
            ->patchJson("/api/v1/society/staff/members/{$staffId}", ['status' => 'inactive'])
            ->assertStatus(404);
        $this->withToken($tokenB)->withHeaders($headersB)
            ->postJson("/api/v1/society/facilities/{$facilityId}/book", [
                'booking_date' => $bookDate,
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(404);
    }
}
