<?php

namespace App\Enums;

enum OrganizationType: string
{
    case GeneralHospital = 'general_hospital';
    case SpecializedHospital = 'specialized_hospital';
    case MedicalCenter = 'medical_center';
    case PrivateClinic = 'private_clinic';
    case HealthcareGroup = 'healthcare_group';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::GeneralHospital => 'مستشفى عام',
            self::SpecializedHospital => 'مستشفى متخصص',
            self::MedicalCenter => 'مركز طبي',
            self::PrivateClinic => 'عيادة خاصة',
            self::HealthcareGroup => 'مجموعة صحية',
            self::Other => 'أخرى',
        };
    }
}
