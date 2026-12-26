<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Grants the medical-record (spec 008) permissions on existing installs without
 * re-running RolesPermissionsSeeder (which would reset customised roles), and
 * creates the new clinical roles. Mirrors the seeder's role map for these keys.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'medical_record.view',
        'medical_record.manage',
        'medical_record.index.write',
        'medical_record.fall_assessment.write',
        'medical_record.pain_assessment.write',
        'medical_record.nursing_assessment.write',
        'medical_record.nursing_notes.write',
        'medical_record.health_education.nursing.write',
        'medical_record.health_education.physician.write',
        'medical_record.physician_assessment.write',
        'medical_record.drug_sheet.prescribe',
        'medical_record.drug_sheet.administer',
        'medical_record.preop.ward.write',
        'medical_record.preop.or.write',
        'medical_record.handover.write',
        'medical_record.anesthesia.write',
        'medical_record.pacu.write',
        'medical_record.safety_checklist.write',
        'medical_record.or_nursing.write',
        'medical_record.surgery_report.write',
        'medical_record.discharge.write',
        'medical_record.consent.write',
        'medical_record.ssi.write',
        'medical_record.tracking.write',
        'medical_record.amend',
        'medical_record.workflow.override',
        'medical_record.print',
    ];

    /** @var array<string, array<int, string>> */
    private const ROLE_PERMISSIONS = [
        'admin' => self::PERMISSIONS,
        'nurse' => [
            'medical_record.view', 'medical_record.fall_assessment.write', 'medical_record.pain_assessment.write',
            'medical_record.nursing_assessment.write', 'medical_record.nursing_notes.write', 'medical_record.health_education.nursing.write',
            'medical_record.drug_sheet.administer', 'medical_record.preop.ward.write', 'medical_record.handover.write',
            'medical_record.safety_checklist.write', 'medical_record.tracking.write', 'medical_record.print',
        ],
        'doctor' => [
            'medical_record.view', 'medical_record.physician_assessment.write', 'medical_record.drug_sheet.prescribe',
            'medical_record.health_education.physician.write', 'medical_record.surgery_report.write', 'medical_record.discharge.write',
            'medical_record.consent.write', 'medical_record.safety_checklist.write', 'medical_record.tracking.write', 'medical_record.print',
        ],
        'anesthesiologist' => [
            'dashboard', 'booking.view', 'surgery.view', 'lasik.view', 'laser.view',
            'medical_record.view', 'medical_record.anesthesia.write', 'medical_record.pacu.write', 'medical_record.safety_checklist.write',
            'medical_record.consent.write', 'medical_record.drug_sheet.prescribe', 'medical_record.handover.write',
            'medical_record.tracking.write', 'medical_record.print',
        ],
        'or_nurse' => [
            'dashboard', 'booking.view', 'surgery.view', 'lasik.view', 'laser.view',
            'medical_record.view', 'medical_record.preop.or.write', 'medical_record.or_nursing.write', 'medical_record.handover.write',
            'medical_record.safety_checklist.write', 'medical_record.tracking.write', 'medical_record.print',
        ],
        'pacu_nurse' => [
            'dashboard', 'booking.view', 'surgery.view', 'lasik.view', 'laser.view',
            'medical_record.view', 'medical_record.pacu.write', 'medical_record.handover.write', 'medical_record.drug_sheet.administer',
            'medical_record.tracking.write', 'medical_record.print',
        ],
        'admission_office' => [
            'dashboard', 'booking.view',
            'medical_record.view', 'medical_record.index.write', 'medical_record.consent.write', 'medical_record.tracking.write',
        ],
        'reception' => ['medical_record.view'],
    ];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        foreach (self::ROLE_PERMISSIONS as $roleName => $permissions) {
            $role = in_array($roleName, ['anesthesiologist', 'or_nurse', 'pacu_nurse', 'admission_office'], true)
                ? Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web'])
                : Role::where('name', $roleName)->where('guard_name', 'web')->first();

            $role?->givePermissionTo(array_values(array_filter(
                $permissions,
                fn (string $name) => Permission::where('name', $name)->where('guard_name', 'web')->exists(),
            )));
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Role::whereIn('name', ['anesthesiologist', 'or_nurse', 'pacu_nurse', 'admission_office'])->delete();
        Permission::whereIn('name', self::PERMISSIONS)->delete();
    }
};
