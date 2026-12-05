<?php

namespace Database\Seeders;

use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use Illuminate\Database\Seeder;

class SocietyRbacSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Dashboard & Profile
            ['module' => 'dashboard', 'action' => 'view', 'slug' => 'society.dashboard.view', 'description' => 'View role-specific society dashboard'],
            ['module' => 'society_profile', 'action' => 'view', 'slug' => 'society.profile.view', 'description' => 'View society profile and bye-laws'],
            ['module' => 'society_profile', 'action' => 'edit', 'slug' => 'society.profile.edit', 'description' => 'Update society profile, logo, and bye-laws'],

            // Master Data & Residents
            ['module' => 'buildings', 'action' => 'view', 'slug' => 'society.buildings.view', 'description' => 'View buildings, wings, and floors'],
            ['module' => 'buildings', 'action' => 'manage', 'slug' => 'society.buildings.manage', 'description' => 'Create and edit buildings, wings, and floors'],
            ['module' => 'flats', 'action' => 'view', 'slug' => 'society.flats.view', 'description' => 'View flat directory and occupancy details'],
            ['module' => 'flats', 'action' => 'create', 'slug' => 'society.flats.create', 'description' => 'Create flats inside society'],
            ['module' => 'flats', 'action' => 'edit', 'slug' => 'society.flats.edit', 'description' => 'Update flat details'],
            ['module' => 'flats', 'action' => 'transfer', 'slug' => 'society.flats.transfer', 'description' => 'Transfer flat ownership'],
            ['module' => 'residents', 'action' => 'view', 'slug' => 'society.residents.view', 'description' => 'View registered residents'],
            ['module' => 'residents', 'action' => 'manage', 'slug' => 'society.residents.manage', 'description' => 'Register, edit, and move-out residents'],
            ['module' => 'residents', 'action' => 'verify', 'slug' => 'society.residents.verify', 'description' => 'Verify or reject resident registrations'],
            ['module' => 'tenants', 'action' => 'view', 'slug' => 'society.tenants.view', 'description' => 'View tenant leases'],
            ['module' => 'tenants', 'action' => 'manage', 'slug' => 'society.tenants.manage', 'description' => 'Register, renew, and close tenant leases'],
            ['module' => 'tenants', 'action' => 'approve', 'slug' => 'society.tenants.approve', 'description' => 'Approve or reject tenant onboarding'],
            ['module' => 'tenants', 'action' => 'documents', 'slug' => 'society.tenants.documents', 'description' => 'Upload and download tenant KYC documents'],
            ['module' => 'family', 'action' => 'view', 'slug' => 'society.family.view', 'description' => 'View family members'],
            ['module' => 'family', 'action' => 'manage', 'slug' => 'society.family.manage', 'description' => 'Manage family members and permissions'],
            ['module' => 'vehicles', 'action' => 'view', 'slug' => 'society.vehicles.view', 'description' => 'View registered vehicles'],
            ['module' => 'vehicles', 'action' => 'manage', 'slug' => 'society.vehicles.manage', 'description' => 'Register and edit vehicles'],
            ['module' => 'bulk_imports', 'action' => 'manage', 'slug' => 'society.bulk_imports.manage', 'description' => 'Import flats, residents, and vehicles via CSV/XLSX'],

            // Society RBAC & Users
            ['module' => 'roles', 'action' => 'view', 'slug' => 'society.roles.view', 'description' => 'View society roles and permission matrix'],
            ['module' => 'roles', 'action' => 'manage', 'slug' => 'society.roles.manage', 'description' => 'Customize role permissions within society'],
            ['module' => 'users', 'action' => 'view', 'slug' => 'society.users.view', 'description' => 'View assigned society users and roles'],
            ['module' => 'users', 'action' => 'manage', 'slug' => 'society.users.manage', 'description' => 'Invite, assign, and manage society members and staff'],

            // Gatekeeper & Operations (Phases 4-10 foundations)
            ['module' => 'visitors', 'action' => 'view', 'slug' => 'society.visitors.view', 'description' => 'View visitor logs and passes'],
            ['module' => 'visitors', 'action' => 'checkin', 'slug' => 'society.visitors.checkin', 'description' => 'Record gate visitor entry/exit'],
            ['module' => 'visitors', 'action' => 'approve', 'slug' => 'society.visitors.approve', 'description' => 'Approve or reject incoming visitors'],
            ['module' => 'visitors', 'action' => 'manage', 'slug' => 'society.visitors.manage', 'description' => 'Supervise gate visitor operations'],
            ['module' => 'deliveries', 'action' => 'view', 'slug' => 'society.deliveries.view', 'description' => 'View parcel deliveries'],
            ['module' => 'deliveries', 'action' => 'manage', 'slug' => 'society.deliveries.manage', 'description' => 'Log and release deliveries at gate'],
            ['module' => 'domestic_help', 'action' => 'view', 'slug' => 'society.domestic_help.view', 'description' => 'View domestic help attendance and directory'],
            ['module' => 'domestic_help', 'action' => 'checkin', 'slug' => 'society.domestic_help.checkin', 'description' => 'Record domestic help gate check-in and check-out'],
            ['module' => 'domestic_help', 'action' => 'manage', 'slug' => 'society.domestic_help.manage', 'description' => 'Manage domestic help registration and gate passes'],

            // Billing, Accounting & Finance
            ['module' => 'billing', 'action' => 'view', 'slug' => 'society.billing.view', 'description' => 'View maintenance invoices and dues'],
            ['module' => 'billing', 'action' => 'manage', 'slug' => 'society.billing.manage', 'description' => 'Generate and configure maintenance bills'],
            ['module' => 'payments', 'action' => 'record', 'slug' => 'society.payments.record', 'description' => 'Record and verify maintenance payments'],
            ['module' => 'accounting', 'action' => 'view', 'slug' => 'society.accounting.view', 'description' => 'View ledgers, expenses, and financial statements'],
            ['module' => 'accounting', 'action' => 'manage', 'slug' => 'society.accounting.manage', 'description' => 'Manage vouchers, expenses, and vendors'],

            // Complaints, Notices, Facilities, Staff, Assets, Reports
            ['module' => 'complaints', 'action' => 'view', 'slug' => 'society.complaints.view', 'description' => 'View complaints and helpdesk tickets'],
            ['module' => 'complaints', 'action' => 'create', 'slug' => 'society.complaints.create', 'description' => 'Raise helpdesk tickets'],
            ['module' => 'complaints', 'action' => 'assign', 'slug' => 'society.complaints.assign', 'description' => 'Assign tickets to maintenance/housekeeping staff'],
            ['module' => 'complaints', 'action' => 'resolve', 'slug' => 'society.complaints.resolve', 'description' => 'Update and resolve assigned tickets'],
            ['module' => 'notices', 'action' => 'view', 'slug' => 'society.notices.view', 'description' => 'Read society notices and announcements'],
            ['module' => 'notices', 'action' => 'manage', 'slug' => 'society.notices.manage', 'description' => 'Publish society notices and polls'],
            ['module' => 'facilities', 'action' => 'view', 'slug' => 'society.facilities.view', 'description' => 'View amenities and clubhouses'],
            ['module' => 'facilities', 'action' => 'book', 'slug' => 'society.facilities.book', 'description' => 'Book society amenities'],
            ['module' => 'facilities', 'action' => 'manage', 'slug' => 'society.facilities.manage', 'description' => 'Manage amenity slots and approvals'],
            ['module' => 'parking', 'action' => 'view', 'slug' => 'society.parking.view', 'description' => 'View parking allocations'],
            ['module' => 'parking', 'action' => 'manage', 'slug' => 'society.parking.manage', 'description' => 'Allocate parking slots'],
            ['module' => 'staff', 'action' => 'view', 'slug' => 'society.staff.view', 'description' => 'View society staff and shifts'],
            ['module' => 'staff', 'action' => 'manage', 'slug' => 'society.staff.manage', 'description' => 'Manage society staff shifts and leave'],
            ['module' => 'staff', 'action' => 'attendance', 'slug' => 'society.staff.attendance', 'description' => 'Check in/out for staff shift attendance'],
            ['module' => 'assets', 'action' => 'view', 'slug' => 'society.assets.view', 'description' => 'View society assets and AMC'],
            ['module' => 'assets', 'action' => 'manage', 'slug' => 'society.assets.manage', 'description' => 'Manage assets and inventory'],
            ['module' => 'reports', 'action' => 'view', 'slug' => 'society.reports.view', 'description' => 'View society analytics and operational reports'],
            ['module' => 'audit_logs', 'action' => 'view', 'slug' => 'society.audit_logs.view', 'description' => 'View society audit trails'],
        ];

        foreach ($permissions as $perm) {
            Permission::query()->updateOrCreate(
                ['slug' => $perm['slug']],
                [
                    'scope' => 'society',
                    'module' => $perm['module'],
                    'action' => $perm['action'],
                    'description' => $perm['description'],
                ]
            );
        }

        $allSocietyPermissionIds = Permission::query()->where('scope', 'society')->pluck('id', 'slug');

        $rolesConfig = [
            'society_admin' => [
                'name' => 'Society Admin',
                'description' => 'Primary administrator of a residential society with full access',
                'permissions' => $allSocietyPermissionIds->keys()->all(),
            ],
            'chairman' => [
                'name' => 'Chairman',
                'description' => 'Managing committee chairman oversight and approvals',
                'permissions' => [
                    'society.dashboard.view', 'society.profile.view', 'society.buildings.view',
                    'society.flats.view', 'society.residents.view', 'society.residents.verify',
                    'society.tenants.view', 'society.tenants.approve', 'society.vehicles.view',
                    'society.roles.view', 'society.users.view', 'society.visitors.view',
                    'society.billing.view', 'society.accounting.view', 'society.complaints.view',
                    'society.complaints.assign', 'society.notices.view', 'society.notices.manage',
                    'society.facilities.view', 'society.facilities.manage', 'society.staff.view',
                    'society.assets.view', 'society.reports.view', 'society.audit_logs.view',
                ],
            ],
            'secretary' => [
                'name' => 'Secretary',
                'description' => 'Society governance, residents, tenants, notices, and facility management',
                'permissions' => [
                    'society.dashboard.view', 'society.profile.view', 'society.profile.edit',
                    'society.buildings.view', 'society.buildings.manage', 'society.flats.view',
                    'society.flats.edit', 'society.residents.view', 'society.residents.manage',
                    'society.residents.verify', 'society.tenants.view', 'society.tenants.manage',
                    'society.tenants.approve', 'society.tenants.documents', 'society.family.view',
                    'society.vehicles.view', 'society.vehicles.manage', 'society.users.view',
                    'society.complaints.view', 'society.complaints.assign', 'society.notices.view',
                    'society.notices.manage', 'society.facilities.view', 'society.facilities.manage',
                    'society.staff.view', 'society.staff.manage', 'society.reports.view',
                ],
            ],
            'treasurer' => [
                'name' => 'Treasurer',
                'description' => 'Financial governance, billing, collections, and expense approvals',
                'permissions' => [
                    'society.dashboard.view', 'society.profile.view', 'society.flats.view',
                    'society.residents.view', 'society.billing.view', 'society.billing.manage',
                    'society.payments.record', 'society.accounting.view', 'society.accounting.manage',
                    'society.notices.view', 'society.assets.view', 'society.reports.view',
                ],
            ],
            'committee_member' => [
                'name' => 'Committee Member',
                'description' => 'Managing committee member participation and oversight',
                'permissions' => [
                    'society.dashboard.view', 'society.profile.view', 'society.buildings.view',
                    'society.flats.view', 'society.residents.view', 'society.tenants.view',
                    'society.visitors.view', 'society.billing.view', 'society.complaints.view',
                    'society.complaints.create', 'society.notices.view', 'society.facilities.view',
                    'society.facilities.book', 'society.reports.view',
                ],
            ],
            'accountant' => [
                'name' => 'Accountant',
                'description' => 'Billing generation, receipts, vouchers, and general ledger reconciliation',
                'permissions' => [
                    'society.dashboard.view', 'society.flats.view', 'society.residents.view',
                    'society.billing.view', 'society.billing.manage', 'society.payments.record',
                    'society.accounting.view', 'society.accounting.manage', 'society.reports.view',
                ],
            ],
            'security_supervisor' => [
                'name' => 'Security Supervisor',
                'description' => 'Gate security oversight, guard shifts, parking, and incident handling',
                'permissions' => [
                    'society.dashboard.view', 'society.buildings.view', 'society.flats.view',
                    'society.vehicles.view', 'society.visitors.view', 'society.visitors.checkin',
                    'society.visitors.manage', 'society.deliveries.view', 'society.deliveries.manage',
                    'society.domestic_help.view', 'society.domestic_help.checkin', 'society.domestic_help.manage',
                    'society.parking.view', 'society.parking.manage', 'society.staff.view',
                    'society.staff.attendance', 'society.complaints.view', 'society.complaints.create',
                    'society.notices.view',
                ],
            ],
            'security_guard' => [
                'name' => 'Security Guard',
                'description' => 'Gatekeeper visitor check-in, deliveries, and domestic help entry',
                'permissions' => [
                    'society.dashboard.view', 'society.buildings.view', 'society.flats.view',
                    'society.vehicles.view', 'society.visitors.view', 'society.visitors.checkin',
                    'society.deliveries.view', 'society.deliveries.manage',
                    'society.domestic_help.view', 'society.domestic_help.checkin', 'society.parking.view', 'society.staff.attendance',
                    'society.notices.view',
                ],
            ],
            'resident' => [
                'name' => 'Resident / Flat Owner',
                'description' => 'Flat owner access for visitors, household, dues, complaints, and amenities',
                'permissions' => [
                    'society.dashboard.view', 'society.profile.view', 'society.flats.view',
                    'society.family.view', 'society.family.manage', 'society.vehicles.view',
                    'society.vehicles.manage', 'society.tenants.view', 'society.visitors.view',
                    'society.visitors.approve', 'society.deliveries.view', 'society.domestic_help.view',
                    'society.billing.view', 'society.complaints.view', 'society.complaints.create',
                    'society.notices.view', 'society.facilities.view', 'society.facilities.book',
                    'society.parking.view',
                ],
            ],
            'tenant' => [
                'name' => 'Tenant',
                'description' => 'Tenant resident access for visitors, personal dues, complaints, and amenities',
                'permissions' => [
                    'society.dashboard.view', 'society.profile.view', 'society.flats.view',
                    'society.family.view', 'society.family.manage', 'society.vehicles.view',
                    'society.vehicles.manage', 'society.visitors.view', 'society.visitors.approve',
                    'society.deliveries.view', 'society.domestic_help.view', 'society.billing.view',
                    'society.complaints.view', 'society.complaints.create', 'society.notices.view',
                    'society.facilities.view', 'society.facilities.book', 'society.parking.view',
                ],
            ],
            'society_employee' => [
                'name' => 'Society Employee',
                'description' => 'Society staff member with assigned operations and attendance',
                'permissions' => [
                    'society.dashboard.view', 'society.notices.view', 'society.complaints.view',
                    'society.complaints.resolve', 'society.staff.attendance',
                ],
            ],
            'housekeeping_staff' => [
                'name' => 'Housekeeping Staff',
                'description' => 'Housekeeping personnel managing cleaning tasks and shift attendance',
                'permissions' => [
                    'society.dashboard.view', 'society.notices.view', 'society.complaints.view',
                    'society.complaints.resolve', 'society.staff.attendance',
                ],
            ],
            'maintenance_staff' => [
                'name' => 'Maintenance Staff',
                'description' => 'Plumbing, electrical, and facility maintenance technicians',
                'permissions' => [
                    'society.dashboard.view', 'society.notices.view', 'society.complaints.view',
                    'society.complaints.resolve', 'society.assets.view', 'society.staff.attendance',
                ],
            ],
        ];

        foreach ($rolesConfig as $slug => $config) {
            $role = Role::query()->updateOrCreate(
                ['scope' => 'society', 'society_id' => null, 'slug' => $slug],
                [
                    'name' => $config['name'],
                    'description' => $config['description'],
                    'is_system' => true,
                ]
            );

            $permIds = collect($config['permissions'])
                ->map(fn (string $permSlug) => $allSocietyPermissionIds->get($permSlug))
                ->filter()
                ->values()
                ->all();

            $role->permissions()->sync($permIds);
        }
    }
}

