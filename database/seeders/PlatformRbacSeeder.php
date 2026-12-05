<?php

namespace Database\Seeders;

use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use Illuminate\Database\Seeder;

class PlatformRbacSeeder extends Seeder
{
    public function run(): void
    {
        $platformPermissions = [
            ['module' => 'dashboard', 'action' => 'view', 'slug' => 'platform.dashboard.view', 'description' => 'View platform dashboard KPIs'],
            ['module' => 'societies', 'action' => 'view', 'slug' => 'platform.societies.view', 'description' => 'View societies and usage'],
            ['module' => 'societies', 'action' => 'create', 'slug' => 'platform.societies.create', 'description' => 'Register new societies'],
            ['module' => 'societies', 'action' => 'edit', 'slug' => 'platform.societies.edit', 'description' => 'Edit society profiles and status'],
            ['module' => 'societies', 'action' => 'manage', 'slug' => 'platform.societies.manage', 'description' => 'Activate/deactivate societies and assign admins'],
            ['module' => 'plans', 'action' => 'view', 'slug' => 'platform.plans.view', 'description' => 'View subscription plans'],
            ['module' => 'plans', 'action' => 'manage', 'slug' => 'platform.plans.manage', 'description' => 'Create and edit subscription plans'],
            ['module' => 'subscriptions', 'action' => 'view', 'slug' => 'platform.subscriptions.view', 'description' => 'View subscriptions, invoices and payments'],
            ['module' => 'subscriptions', 'action' => 'manage', 'slug' => 'platform.subscriptions.manage', 'description' => 'Activate, upgrade, downgrade, extend, suspend, cancel, renew subscriptions'],
            ['module' => 'users', 'action' => 'view', 'slug' => 'platform.users.view', 'description' => 'View platform staff users'],
            ['module' => 'users', 'action' => 'manage', 'slug' => 'platform.users.manage', 'description' => 'Create, edit, activate/deactivate platform staff users'],
            ['module' => 'modules', 'action' => 'manage', 'slug' => 'platform.modules.manage', 'description' => 'Activate/deactivate society modules'],
            ['module' => 'support', 'action' => 'view', 'slug' => 'platform.support.view', 'description' => 'View support tickets'],
            ['module' => 'support', 'action' => 'manage', 'slug' => 'platform.support.manage', 'description' => 'Reply to and resolve support tickets'],
            ['module' => 'announcements', 'action' => 'manage', 'slug' => 'platform.announcements.manage', 'description' => 'Manage platform announcements and notifications'],
            ['module' => 'settings', 'action' => 'configure', 'slug' => 'platform.settings.configure', 'description' => 'Configure global platform settings'],
            ['module' => 'audit_logs', 'action' => 'view', 'slug' => 'platform.audit_logs.view', 'description' => 'View platform audit logs and login history'],
            ['module' => 'health', 'action' => 'view', 'slug' => 'platform.health.view', 'description' => 'View system health dashboard'],
        ];

        foreach ($platformPermissions as $perm) {
            Permission::query()->updateOrCreate(
                ['slug' => $perm['slug']],
                [
                    'scope' => 'platform',
                    'module' => $perm['module'],
                    'action' => $perm['action'],
                    'description' => $perm['description'],
                ]
            );
        }

        $superAdmin = Role::query()->updateOrCreate(
            ['scope' => 'platform', 'society_id' => null, 'slug' => 'super_admin'],
            ['name' => 'Super Admin', 'description' => 'Full SaaS platform ownership access', 'is_system' => true]
        );
        $superAdmin->permissions()->sync(Permission::query()->where('scope', 'platform')->pluck('id'));

        $supportRole = Role::query()->updateOrCreate(
            ['scope' => 'platform', 'society_id' => null, 'slug' => 'platform_support'],
            ['name' => 'Platform Support', 'description' => 'Support tickets, society lookup, and announcements', 'is_system' => true]
        );
        $supportRole->permissions()->sync(
            Permission::query()->whereIn('slug', [
                'platform.dashboard.view',
                'platform.societies.view',
                'platform.support.view',
                'platform.support.manage',
                'platform.announcements.manage',
                'platform.health.view',
            ])->pluck('id')
        );

        $financeRole = Role::query()->updateOrCreate(
            ['scope' => 'platform', 'society_id' => null, 'slug' => 'platform_finance'],
            ['name' => 'Platform Finance', 'description' => 'Subscription plans, billing, invoices, and payments', 'is_system' => true]
        );
        $financeRole->permissions()->sync(
            Permission::query()->whereIn('slug', [
                'platform.dashboard.view',
                'platform.societies.view',
                'platform.plans.view',
                'platform.plans.manage',
                'platform.subscriptions.view',
                'platform.subscriptions.manage',
            ])->pluck('id')
        );

        // Global template role for assigning Society Admin in Phase 1
        Role::query()->updateOrCreate(
            ['scope' => 'society', 'society_id' => null, 'slug' => 'society_admin'],
            ['name' => 'Society Admin', 'description' => 'Primary administrator of a residential society', 'is_system' => true]
        );
    }
}
