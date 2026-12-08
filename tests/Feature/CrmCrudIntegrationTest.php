<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Project;
use App\Models\SiteVisit;
use App\Models\Tower;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CrmCrudIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $superadmin;
    protected User $admin;
    protected User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->superadmin = User::factory()->create(['email' => 'superadmin@test.com', 'is_active' => true]);
        $this->superadmin->assignRole('superadmin');

        $this->admin = User::factory()->create(['email' => 'admin@test.com', 'is_active' => true]);
        $this->admin->assignRole('admin');

        $this->employeeUser = User::factory()->create(['email' => 'emp@test.com', 'is_active' => true]);
        $this->employeeUser->assignRole('employee');
    }

    public function test_users_crud_boolean_is_active_and_custom_role_employees_listing(): void
    {
        $this->actingAs($this->superadmin, 'api');

        // Create custom role via normalized RBAC endpoint
        $roleRes = $this->postJson('/api/rbac/roles', [
            'name' => '  Sales-Lead ',
            'permissions' => ['view-all-leads', 'create-leads', 'update-leads'],
        ]);
        $roleRes->assertStatus(201)->assertJsonPath('data.name', 'sales-lead');

        // Duplicate normalized name rejected
        $this->postJson('/api/rbac/roles', [
            'name' => 'SALES-LEAD',
            'permissions' => ['view-own-leads'],
        ])->assertStatus(422);

        // Create user with custom role
        $createRes = $this->postJson('/api/users', [
            'name' => 'Custom Agent',
            'email' => 'custom@test.com',
            'password' => 'Secret123!',
            'role' => 'sales-lead',
        ]);
        $createRes->assertStatus(201);
        $userId = $createRes->json('data.id');

        // Verify employees endpoint includes non-superadmin custom roles
        $empList = $this->getJson('/api/users/employees');
        $empList->assertStatus(200);
        $emails = collect($empList->json('data'))->pluck('email')->all();
        $this->assertContains('custom@test.com', $emails);
        $this->assertContains('emp@test.com', $emails);
        $this->assertNotContains('superadmin@test.com', $emails);

        // Edit user email, password, and is_active boolean
        $updateRes = $this->patchJson("/api/users/{$userId}", [
            'name' => 'Custom Agent Updated',
            'email' => 'custom.updated@test.com',
            'password' => 'NewSecret123!',
            'role' => 'sales-lead',
            'is_active' => false,
        ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('data.email', 'custom.updated@test.com')
            ->assertJsonPath('data.is_active', false);

        // Index returns strict boolean is_active
        $indexRes = $this->getJson('/api/users');
        $indexRes->assertStatus(200);
        $target = collect($indexRes->json('data'))->firstWhere('id', $userId);
        $this->assertFalse($target['is_active']);
    }

    public function test_leads_store_update_duplicate_exclusion_assignment_sla_and_accept(): void
    {
        $this->actingAs($this->admin, 'api');

        $project = Project::create([
            'name' => 'Skyline Towers',
            'code' => 'SKY-01',
            'type' => 'residential',
            'status' => 'active',
        ]);

        // Create Lead 1
        $lead1Res = $this->postJson('/api/leads', [
            'name' => 'Lead One',
            'phone' => '9876543210',
            'email' => 'lead1@test.com',
            'source' => 'website',
            'service_type' => 'new_project',
            'lead_date' => '2026-12-01',
            'project_id' => $project->id,
            'budget_min' => 5000000,
            'budget_max' => 8000000,
        ]);
        $lead1Res->assertStatus(201)
            ->assertJsonPath('data.project_id', $project->id)
            ->assertJsonPath('data.service_type', 'new_project');
        $lead1Id = $lead1Res->json('data.id');

        // Create Lead 2
        $lead2Res = $this->postJson('/api/leads', [
            'name' => 'Lead Two',
            'phone' => '9876543211',
            'email' => 'lead2@test.com',
            'source' => 'other',
        ]);
        $lead2Res->assertStatus(201);

        // Updating Lead 1 with Lead 2 phone should fail duplicate validation
        $this->patchJson("/api/leads/{$lead1Id}", [
            'phone' => '9876543211',
        ])->assertStatus(422);

        // Updating Lead 1 keeping its own phone + assigning to employee triggers SLA fields
        $assignRes = $this->patchJson("/api/leads/{$lead1Id}", [
            'phone' => '9876543210',
            'city' => 'Ahmedabad',
            'locality' => 'SG Highway',
            'listing_id' => 'LST-99',
            'lead_provider_ref' => 'REF-99',
            'assigned_to' => $this->employeeUser->id,
        ]);
        $assignRes->assertStatus(200)
            ->assertJsonPath('data.city', 'Ahmedabad')
            ->assertJsonPath('data.assignment_status', 'pending');
        $this->assertNotNull($assignRes->json('data.sla_expires_at'));

        // Employee accepts assigned lead
        $this->actingAs($this->employeeUser, 'api');
        $acceptRes = $this->postJson("/api/leads/{$lead1Id}/accept");
        $acceptRes->assertStatus(200)
            ->assertJsonPath('data.assignment_status', 'accepted');
        $this->assertNotNull($acceptRes->json('data.accepted_at'));

        // Admin unassigns lead -> clears assignment_status and sla_expires_at
        $this->actingAs($this->admin, 'api');
        $unassignRes = $this->patchJson("/api/leads/{$lead1Id}", [
            'assigned_to' => null,
        ]);
        $unassignRes->assertStatus(200)
            ->assertJsonPath('data.assignment_status', null)
            ->assertJsonPath('data.sla_expires_at', null);

        // Custom role with view-all-leads permission sees both leads (not restricted to own leads)
        Role::firstOrCreate(['name' => 'auditor', 'guard_name' => 'api'])
            ->syncPermissions(['view-all-leads']);
        $auditor = User::factory()->create(['email' => 'auditor@test.com', 'is_active' => true]);
        $auditor->assignRole('auditor');
        $this->actingAs($auditor, 'api');
        $this->getJson('/api/leads')->assertStatus(200)->assertJsonCount(2, 'data');
        $this->getJson('/api/leads/counts')->assertStatus(200)->assertJsonPath('data.all', 2);
    }

    public function test_projects_inventory_bookings_and_payments_crud(): void
    {
        $this->actingAs($this->admin, 'api');

        // Create & Update Project including Excel fields + plot/under_construction enums
        $projRes = $this->postJson('/api/projects', [
            'name' => 'Green Valley',
            'code' => 'GV-100',
            'type' => 'plot',
            'status' => 'under_construction',
            'sr_no' => 'SR-1',
            'project_type' => 'Plotted',
            'project_status' => 'RERA Approved',
            'passession' => 'Dec 2027',
            'price' => '4500/sqft',
            'size_sqft' => '1800',
            'contact_person' => 'Rohan',
            'contact_number' => '9998887776',
            'brochure_link' => 'https://example.com/brochure.pdf',
            'remarks' => 'Corner plots available',
        ]);
        $projRes->assertStatus(201)
            ->assertJsonPath('data.sr_no', 'SR-1')
            ->assertJsonPath('data.remarks', 'Corner plots available');
        $projectId = $projRes->json('data.id');

        $this->patchJson("/api/projects/{$projectId}", [
            'remarks' => 'Updated remarks',
            'brochure_link' => 'https://example.com/v2.pdf',
        ])->assertStatus(200)->assertJsonPath('data.remarks', 'Updated remarks');

        // Tower & Unit CRUD
        $towerRes = $this->postJson("/api/projects/{$projectId}/towers", [
            'tower_name' => 'Block A',
            'total_floors' => 10,
            'units_per_floor' => 4,
            'has_lift' => true,
        ]);
        $towerRes->assertStatus(201);
        $towerId = $towerRes->json('data.id');

        $unitRes = $this->postJson("/api/towers/{$towerId}/units", [
            'unit_number' => 'A-101',
            'floor_number' => 1,
            'bhk_type' => '3BHK',
            'base_price' => 5000000,
            'total_price' => 5500000,
            'status' => 'available',
        ]);
        $unitRes->assertStatus(201);
        $unitId = $unitRes->json('data.id');

        $unit2Res = $this->postJson("/api/towers/{$towerId}/units", [
            'unit_number' => 'A-102',
            'floor_number' => 1,
            'bhk_type' => '2BHK',
            'status' => 'available',
        ]);
        $unit2Res->assertStatus(201);
        $unit2Id = $unit2Res->json('data.id');

        // Delete available unit2 succeeds
        $this->deleteJson("/api/units/{$unit2Id}")->assertStatus(200);

        // Create Booking & Update Booking & Payments
        $bookingRes = $this->postJson('/api/bookings', [
            'unit_id' => $unitId,
            'customer_name' => 'Amit Shah',
            'customer_phone' => '9123456780',
            'booking_date' => '2026-12-05',
            'booking_amount' => 500000,
            'agreement_status' => 'draft',
        ]);
        $bookingRes->assertStatus(201);
        $bookingId = $bookingRes->json('data.id');

        $this->assertEquals('booked', Unit::find($unitId)->status);

        $bookingUpd = $this->patchJson("/api/bookings/{$bookingId}", [
            'agreement_status' => 'signed',
            'booking_amount' => 600000,
        ]);
        $bookingUpd->assertStatus(200)
            ->assertJsonPath('data.agreement_status', 'signed')
            ->assertJsonPath('data.unit.tower.project.id', $projectId);

        $payRes = $this->postJson("/api/bookings/{$bookingId}/payments", [
            'payment_type' => 'booking',
            'amount' => 250000,
            'payment_status' => 'pending',
        ]);
        $payRes->assertStatus(201);
        $paymentId = $payRes->json('data.id');

        $this->patchJson("/api/payments/{$paymentId}", [
            'amount' => 300000,
            'payment_status' => 'paid',
            'paid_date' => '2026-12-06',
        ])->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_employees_and_hrm_superadmin_permissions_and_clockout_guards(): void
    {
        $this->actingAs($this->superadmin, 'api');

        // Create Employee with Excel fields & linked user_id
        $empRes = $this->postJson('/api/employees', [
            'user_id' => $this->superadmin->id,
            'employee_code' => 'EMP-001',
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'super.emp@test.com',
            'phone' => '9876500000',
            'department' => 'Legal',
            'designation' => 'Director',
            'employment_type' => 'full_time',
            'status' => 'active',
            'joining_date' => '2026-01-01',
            'sr_no' => '1',
            'gender' => 'Male',
            'manager' => 'Board',
            'device_assigned' => 'Laptop',
            'laptop_model' => 'ThinkPad',
            'location' => 'HQ',
        ]);
        $empRes->assertStatus(201)
            ->assertJsonPath('data.department', 'Legal')
            ->assertJsonPath('data.laptop_model', 'ThinkPad');
        $empId = $empRes->json('data.id');

        // Update clearing optional Excel field to null
        $this->patchJson("/api/employees/{$empId}", [
            'laptop_model' => null,
            'location' => 'Branch B',
        ])->assertStatus(200)
            ->assertJsonPath('data.laptop_model', null)
            ->assertJsonPath('data.location', 'Branch B');

        // Superadmin can access HRM attendances, leaves, payrolls (regression test for 'super-admin' typo)
        $this->getJson('/api/hrm/attendances')->assertStatus(200)->assertJsonStructure(['data', 'meta' => ['page', 'limit', 'current_page', 'total_pages', 'total']]);
        $this->getJson('/api/hrm/leaves')->assertStatus(200)->assertJsonStructure(['data', 'meta' => ['page', 'limit']]);
        $this->getJson('/api/hrm/payrolls')->assertStatus(200)->assertJsonStructure(['data', 'meta' => ['page', 'limit']]);

        // Clock-out without clock-in fails gracefully with 400
        $this->postJson('/api/hrm/attendance/clock-out')->assertStatus(400);

        // Clock-in with office default coordinates succeeds, clock-out succeeds once, second clock-out blocked
        $this->postJson('/api/hrm/attendance/clock-in', [
            'latitude' => 23.0225,
            'longitude' => 72.5714,
        ])->assertStatus(200);

        $todayRes = $this->getJson('/api/hrm/attendance/today')->assertStatus(200);
        $this->assertNotNull($todayRes->json('data.attendance.clock_in'));

        $this->postJson('/api/hrm/attendance/clock-out')->assertStatus(200);
        $this->postJson('/api/hrm/attendance/clock-out')->assertStatus(400);
    }

    public function test_site_visits_status_update_activity_filters_and_dashboard(): void
    {
        $this->actingAs($this->admin, 'api');

        $project = Project::create([
            'name' => 'Palm Meadows',
            'code' => 'PM-01',
            'type' => 'residential',
            'status' => 'active',
        ]);

        $lead = Lead::create([
            'lead_number' => 'LD-2026-0001',
            'name' => 'Visitor Lead',
            'phone' => '9000011111',
            'source' => 'website',
            'status' => 'new',
            'priority' => 'medium',
            'created_by' => $this->admin->id,
        ]);

        // Schedule Site Visit resolves project_id automatically by name
        $svRes = $this->postJson("/api/leads/{$lead->id}/site-visits", [
            'project_name' => 'Palm Meadows',
            'location' => 'North Gate',
            'scheduled_at' => '2026-12-10T10:00:00Z',
            'attended_by' => $this->employeeUser->id,
        ]);
        $svRes->assertStatus(201);
        $svId = $svRes->json('data.id');
        $this->assertEquals($project->id, SiteVisit::find($svId)->project_id);

        // Update site visit status to no_show via new PATCH /site-visits/{id}/status endpoint
        $this->patchJson("/api/site-visits/{$svId}/status", [
            'status' => 'no_show',
            'notes' => 'Client did not arrive',
        ])->assertStatus(200)->assertJsonPath('data.status', 'no_show');

        // Activity log date filtering, Dashboard date filtering, and Reports endpoints
        $this->getJson('/api/activity?date_from=2026-01-01&date_to=2026-12-31')->assertStatus(200);
        $this->getJson('/api/dashboard?date_from=2026-01-01&date_to=2026-12-31')->assertStatus(200);
        $this->getJson('/api/reports/sales?date_from=2026-01-01&date_to=2026-12-31')->assertStatus(200);
        $this->getJson('/api/reports/leads')->assertStatus(200);
        $this->getJson('/api/reports/sla')->assertStatus(200);
    }
}
