<?php

namespace Tests\Unit;

use App\Http\Controllers\AdminController;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TenantAndWhatsAppPermissionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        parent::tearDown();
    }

    public function test_whatsapp_send_wa_permission_is_excluded_from_roles_and_route_removed(): void
    {
        $this->assertFalse(Route::has('bookings.send-wa'));

        $hotel = Hotel::firstOrFail();
        setPermissionsTeamId($hotel->id);
        $admin = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['Admin', 'Super Admin']))->first()
            ?? User::firstOrFail();
        $this->actingAs($admin);
        session(['active_hotel_id' => $hotel->id]);

        $view = app(AdminController::class)->roles();
        $data = $view->getData();
        $permissionNames = $data['permissions']->pluck('name')->all();

        $this->assertNotContains('bookings.send-wa', $permissionNames);

        // Tenants group must include all tenant permissions including manage tenants
        $tenantsGroup = $data['permissionGroups']['Tenants']['permissions'] ?? [];
        $tenantPermNames = collect($tenantsGroup)->pluck('name')->all();
        $this->assertContains('tenants.manage', $tenantPermNames);
        $this->assertContains('tenants.billing', $tenantPermNames);
        $this->assertContains('tenants.monitoring', $tenantPermNames);
        $this->assertContains('manage tenants', $tenantPermNames);
    }

    public function test_tenant_routes_require_tenant_permissions_not_manage_system(): void
    {
        $hotel = Hotel::firstOrFail();
        setPermissionsTeamId($hotel->id);

        foreach (['manage system', 'manage maintenance', 'manage tenants', 'tenants.manage', 'tenants.billing', 'tenants.monitoring'] as $permName) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }

        $roleWithoutTenant = Role::create(['name' => 'No Tenant Role ' . uniqid(), 'guard_name' => 'web']);
        $roleWithoutTenant->givePermissionTo(['manage system', 'manage maintenance']);

        $user = User::create([
            'name' => 'No Tenant User',
            'email' => 'notenant_' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'avatar' => 'avatar-1.jpg',
        ]);
        $user->hotels()->attach($hotel->id);
        $user->assignRole($roleWithoutTenant);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($user)
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenants')
            ->assertStatus(403);

        $this->actingAs($user)
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenant-billings')
            ->assertStatus(403);

        $this->actingAs($user)
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenant-monitoring')
            ->assertStatus(403);

        // Grant only tenants.manage -> can access /admin/tenants, still 403 on billings & monitoring
        $roleWithoutTenant->givePermissionTo('tenants.manage');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($user->fresh())
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenants')
            ->assertStatus(200);

        $this->actingAs($user->fresh())
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenant-billings')
            ->assertStatus(403);

        $this->actingAs($user->fresh())
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenant-monitoring')
            ->assertStatus(403);

        // Grant tenants.billing & tenants.monitoring -> can access both
        $roleWithoutTenant->givePermissionTo(['tenants.billing', 'tenants.monitoring']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($user->fresh())
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenant-billings')
            ->assertStatus(200);

        $this->actingAs($user->fresh())
            ->withSession(['active_hotel_id' => $hotel->id])
            ->get('/admin/tenant-monitoring')
            ->assertStatus(200);
    }

    public function test_tenant_sidebar_shows_tenant_management_menu_only_when_permitted(): void
    {
        $hotel = Hotel::firstOrFail();
        setPermissionsTeamId($hotel->id);

        foreach (['manage tenants', 'tenants.manage', 'tenants.billing', 'tenants.monitoring'] as $permName) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }

        $tenant = \App\Models\Tenant::create([
            'hotel_id' => $hotel->id,
            'name' => 'Tenant Sidebar Test ' . uniqid(),
            'owner_name' => 'Owner Test',
            'rent_amount' => 0,
            'rent_due_day' => 1,
            'contract_start' => now()->toDateString(),
            'is_active' => true,
        ]);

        $role = Role::create(['name' => 'Tenant Role Test ' . uniqid(), 'guard_name' => 'web']);

        $user = User::create([
            'name' => 'Tenant User Test',
            'email' => 'tenant_sidebar_' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'avatar' => 'avatar-1.jpg',
            'tenant_id' => $tenant->id,
        ]);
        $user->hotels()->attach($hotel->id);
        $user->assignRole($role);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Without Tenant permissions: sidebar-tenant does not show Tenant Management
        $this->actingAs($user);
        $htmlWithout = view('layouts.sidebar-tenant')->render();
        $this->assertStringNotContainsString('Daftar Tenant', $htmlWithout);
        $this->assertStringNotContainsString('Monitoring Omzet', $htmlWithout);

        // With tenants.manage & tenants.monitoring: sidebar-tenant shows those exact items (and not Billing Sewa)
        $role->givePermissionTo(['tenants.manage', 'tenants.monitoring']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($user->fresh());
        $htmlWith = view('layouts.sidebar-tenant')->render();
        $this->assertStringContainsString('Daftar Tenant', $htmlWith);
        $this->assertStringContainsString('Monitoring Omzet', $htmlWith);
        $this->assertStringNotContainsString('Billing Sewa', $htmlWith);
    }
}
