<?php

namespace Modules\MedicalRecord\Services;

use App\Models\User;
use Modules\Doctor\Models\Doctor;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\MedicalResponsibility;

/**
 * Decides who may write a section: the section's write permission AND one of
 * its responsibilities. A role alone never opens every form of a department —
 * each section names both the permission and the clinical role that owns it.
 */
class ResponsibilityResolver
{
    /** @var array<int, list<MedicalResponsibility>> */
    private array $cache = [];

    /**
     * @return list<MedicalResponsibility>
     */
    public function responsibilitiesOf(User $user): array
    {
        return $this->cache[$user->id] ??= $this->resolve($user);
    }

    public function canWrite(User $user, SectionDefinition $section): bool
    {
        if (! $user->can($section->permission)) {
            return false;
        }

        foreach ($this->responsibilitiesOf($user) as $responsibility) {
            if ($section->allows($responsibility)) {
                return true;
            }
        }

        return false;
    }

    /** The responsibility the user signs a section under (first match). */
    public function signingResponsibility(User $user, SectionDefinition $section): ?MedicalResponsibility
    {
        foreach ($this->responsibilitiesOf($user) as $responsibility) {
            if ($section->allows($responsibility)) {
                return $responsibility;
            }
        }

        return null;
    }

    public function canStart(User $user, FormDefinition $form): bool
    {
        if (! $form->isFillable()) {
            return false;
        }

        if ($user->can('medical_record.manage')) {
            return true;
        }

        foreach ($form->sections as $section) {
            if ($this->canWrite($user, $section)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<MedicalResponsibility>
     */
    private function resolve(User $user): array
    {
        if ($user->hasRole('admin')) {
            return MedicalResponsibility::cases();
        }

        $responsibilities = [];

        if ($user->hasRole('nurse')) {
            $responsibilities[] = MedicalResponsibility::InpatientNurse;
        }
        if ($user->hasRole('or_nurse')) {
            $responsibilities[] = MedicalResponsibility::OrNurse;
        }
        if ($user->hasRole('pacu_nurse')) {
            $responsibilities[] = MedicalResponsibility::PacuNurse;
        }
        if ($user->hasRole('admission_office')) {
            $responsibilities[] = MedicalResponsibility::AdmissionOffice;
        }

        $doctor = Doctor::query()->where('user_id', $user->id)->first(['id', 'is_anesthesiologist']);

        if ($user->hasRole('anesthesiologist') || ($doctor?->is_anesthesiologist && $user->hasRole('doctor'))) {
            $responsibilities[] = MedicalResponsibility::Anesthesiologist;
        } elseif ($user->hasRole('doctor')) {
            $responsibilities[] = MedicalResponsibility::Physician;
            $responsibilities[] = MedicalResponsibility::Surgeon;
        }

        if ($user->can('medical_record.manage')) {
            $responsibilities[] = MedicalResponsibility::Manager;
        }

        return array_values(array_unique($responsibilities, SORT_REGULAR));
    }
}
