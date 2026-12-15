<?php

namespace Modules\MedicalRecord\Enums;

/**
 * Who is clinically responsible for a medical-record section. A user may write a
 * section only when they hold its permission AND one of its responsibilities.
 */
enum MedicalResponsibility: string
{
    case InpatientNurse = 'inpatient_nurse';
    case OrNurse = 'or_nurse';
    case PacuNurse = 'pacu_nurse';
    case Physician = 'physician';
    case Surgeon = 'surgeon';
    case Anesthesiologist = 'anesthesiologist';
    case AdmissionOffice = 'admission_office';
    case Manager = 'manager';

    public function label(): string
    {
        return match ($this) {
            self::InpatientNurse => 'تمريض القسم الداخلي',
            self::OrNurse => 'تمريض العمليات',
            self::PacuNurse => 'تمريض الإفاقة',
            self::Physician => 'طبيب الدور',
            self::Surgeon => 'الجراح',
            self::Anesthesiologist => 'طبيب التخدير',
            self::AdmissionOffice => 'مكتب الدخول',
            self::Manager => 'إدارة الملف الطبي',
        };
    }
}
