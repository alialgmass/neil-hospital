<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * `inventory.costs.view` gates purchase/selling prices and all store
     * finance (the prototype's accountant vs store-keeper split).
     *
     * @var list<string>
     */
    private const PERMISSIONS = [
        'inventory.costs.view',
        'inventory.catalog.write',
        'inventory.settings',
        'supplier_returns.create',
        'lens_exchange.create',
    ];

    /** Roles that already manage purchasing get every new store capability. */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = array_map(
            fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']),
            self::PERMISSIONS,
        );

        foreach (Role::where('guard_name', 'web')->with('permissions')->get() as $role) {
            if ($role->name === 'admin' || $role->permissions->contains('name', 'purchases.create')) {
                $role->givePermissionTo($permissions);
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::whereIn('name', self::PERMISSIONS)->delete();
    }
};
