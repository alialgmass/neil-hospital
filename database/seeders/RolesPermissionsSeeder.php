<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesPermissionsSeeder extends Seeder
{
    /** All system permissions (from spec §6). */
    public const PERMISSIONS = [
        'dashboard',
        'booking.view',
        'booking.create',
        'booking.edit',
        'booking.edit_completed',
        'booking.delete',
        'booking.pay',
        'booking.view_prices',
        'booking.edit_prices',
        'callcenter.view',
        'callcenter.write',
        'clinic.view',
        'clinic.write',
        'examinations.view',
        'examinations.create',
        'examinations.update',
        'examinations.delete',
        'examinations.print',
        'labs.view',
        'labs.write',
        'surgery.view',
        'surgery.write',
        'lasik.view',
        'lasik.write',
        'laser.view',
        'laser.write',
        'treasury.view',
        'treasury.write',
        'treasury.edit',
        'treasury.delete',
        'journal.view',
        'journal.write',
        'journal.delete',
        'accounting.write',
        'reports.financial',
        'reports.clinical',
        'archive.view',
        'archive.create',
        'archive.upload',
        'archive.delete_file',
        'doctors.view',
        'doctors.write',
        'doctors.delete',
        'drpayments.view',
        'drpayments.write',
        'services.view',
        'services.write',
        'inventory.view',
        'inventory.write',
        'purchases.create',
        'purchases.edit',
        'purchases.delete',
        'suppliers.write',
        'suppliers.pay',
        'item_sales.create',
        'stock_issue.write',
        'stock_permits.write',
        'purchase_returns.create',
        'supply_bundles.write',
        'inventory.costs.view',
        'inventory.catalog.write',
        'inventory.settings',
        'supplier_returns.create',
        'lens_exchange.create',
        'stocktake.view',
        'stocktake.adjust',
        'insurance.view',
        'insurance.write',
        'insurance.collect',
        'insurance.audit',
        'insurance.price_lists.edit',
        'hr.view',
        'hr.manage',
        'users.manage',
        'settings.manage',
        'assistant.use',
        'hide_amounts',
        'transfer_medical_record',
    ];

    /** Role → permission map (admin gets everything in run()). */
    private const ROLE_PERMISSIONS = [
        'doctor' => [
            'dashboard',
            'booking.view',
            'clinic.view',
            'clinic.write',
            'examinations.view',
            'examinations.create',
            'examinations.update',
            'examinations.print',
            'labs.view',
            'surgery.view',
            'surgery.write',
            'lasik.view',
            'lasik.write',
            'laser.view',
            'laser.write',
            'reports.clinical',
            'archive.view',
            'archive.create',
            'archive.upload',
            'archive.delete_file',
            'drpayments.view',
            'hide_amounts',
        ],
        'reception' => [
            'dashboard',
            'booking.view',
            'booking.create',
            'booking.edit',
            'booking.view_prices',
            'booking.edit_prices',
            'clinic.view',
            'labs.view',
            'surgery.view',
            'lasik.view',
            'laser.view',
            'transfer_medical_record',
        ],
        'accountant' => [
            'dashboard',
            'booking.view',
            'booking.pay',
            'booking.view_prices',
            'treasury.view',
            'treasury.write',
            'journal.view',
            'journal.write',
            'accounting.write',
            'reports.financial',
            'drpayments.view',
            'drpayments.write',
            'insurance.view',
        ],
        'nurse' => [
            'dashboard',
            'booking.view',
            'booking.create',
            'booking.view_prices',
            'clinic.view',
            'examinations.view',
            'surgery.view',
            'lasik.view',
            'laser.view',
            'inventory.view',
        ],
        'call_center' => [
            'dashboard',
            'callcenter.view',
            'callcenter.write',
            'hide_amounts',
        ],
        'store_keeper' => [
            'dashboard',
            'inventory.view',
            'inventory.write',
            'suppliers.write',
            'suppliers.pay',
            'purchases.create',
            'item_sales.create',
            'stock_issue.write',
            'stock_permits.write',
            'purchase_returns.create',
            'supply_bundles.write',
            'inventory.costs.view',
            'inventory.catalog.write',
            'inventory.settings',
            'supplier_returns.create',
            'lens_exchange.create',
            'stocktake.view',
            'stocktake.adjust',
            'services.view',
        ],
    ];

    public function run(): void
    {
        // Reset cached roles & permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Create all permissions
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        // Create admin role with ALL permissions
        $admin = Role::firstOrCreate(['name' => 'admin']);
        $admin->syncPermissions(self::PERMISSIONS);

        // Create remaining roles with their permission subsets
        foreach (self::ROLE_PERMISSIONS as $roleName => $permissions) {
            $role = Role::firstOrCreate(['name' => $roleName]);
            $role->syncPermissions($permissions);
        }
    }
}
