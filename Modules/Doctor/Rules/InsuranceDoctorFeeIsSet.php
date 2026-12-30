<?php

namespace Modules\Doctor\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorShareLookup;

/**
 * An insurance booking's doctor must have a fee for its service — their own,
 * the service's default, or the center's default insurance fee — otherwise
 * the case would earn the doctor nothing without anyone noticing.
 * Applied to the doctor_id field.
 */
class InsuranceDoctorFeeIsSet implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $serviceId = $this->data['service_id'] ?? null;

        if (blank($value) || blank($serviceId) || ($this->data['pay_method'] ?? null) !== PayMethod::Insurance->value) {
            return;
        }

        if (self::hasFee((string) $value, (string) $serviceId)) {
            return;
        }

        $fail('الطبيب ملوش أتعاب تأمين على الخدمة دي — حدد أتعابه من شاشة الأطباء أو أتعاب الخدمة، أو حط أتعاب تأمين افتراضية.');
    }

    public static function hasFee(string $doctorId, string $serviceId): bool
    {
        $doctor = Doctor::find($doctorId);

        if ($doctor === null || (float) $doctor->feeForService($serviceId) > 0) {
            return true;
        }

        return (float) Service::whereKey($serviceId)->value('default_dr_fee') > 0
            || DoctorShareLookup::insuranceDefaultFee() !== null;
    }
}
