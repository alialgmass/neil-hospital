<?php

namespace Modules\MedicalRecord\Services;

use App\Models\User;
use Modules\Doctor\Models\Doctor;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\MedicalResponsibility;
use Modules\MedicalRecord\Models\FormInstance;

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

    /**
     * With an instance, surgeon-only sections also require being the case's
     * surgeon (the Surgery record of the episode's booking) unless the user
     * manages medical records. When no surgeon is recorded on the case yet,
     * any surgeon may sign.
     */
    public function canWrite(User $user, SectionDefinition $section, ?FormInstance $instance = null): bool
    {
        if (! $user->can($section->permission)) {
            return false;
        }

        $matching = array_values(array_filter(
            $this->responsibilitiesOf($user),
            fn (MedicalResponsibility $responsibility) => $section->allows($responsibility),
        ));

        if ($matching === []) {
            return false;
        }

        if ($instance !== null && $matching === [MedicalResponsibility::Surgeon]) {
            return $user->can('medical_record.manage') || $this->isCaseSurgeon($user, $instance);
        }

        return true;
    }

    private function isCaseSurgeon(User $user, FormInstance $instance): bool
    {
        $surgeonId = $instance->booking?->surgery?->surgeon_id;

        if ($surgeonId === null) {
            return true;
        }

        return Doctor::query()->whereKey($surgeonId)->where('user_id', $user->id)->exists();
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

    /**
     * Amend a signed section: its own signer (still responsible for it), or a
     * holder of medical_record.amend who is responsible for it or manages records.
     */
    public function canAmend(User $user, SectionDefinition $section, ?int $signedBy, ?FormInstance $instance = null): bool
    {
        $responsible = $this->canWrite($user, $section, $instance);

        if ($signedBy === $user->id && $responsible) {
            return true;
        }

        return $user->can('medical_record.amend') && ($responsible || $user->can('medical_record.manage'));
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
