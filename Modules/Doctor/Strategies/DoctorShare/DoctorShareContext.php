<?php

namespace Modules\Doctor\Strategies\DoctorShare;

use App\Enums\Department;
use App\Enums\EyeSide;
use BackedEnum;
use Modules\Booking\Enums\PayMethod;
use Modules\Doctor\Models\Doctor;

/**
 * Everything a share strategy needs, whether the booking came in as a Booking
 * model (payment path) or a plain bookings table row (claims report path).
 */
final readonly class DoctorShareContext
{
    /**
     * @param  float  $netAmount  Amount the share is computed on, already net of the development-fund fee.
     * @param  bool  $isFirstPayment  Flat fees and one-off deductions apply to the first payment only;
     *                                a whole-booking calculation counts as a single first payment.
     */
    public function __construct(
        public Doctor $doctor,
        public string $bookingId,
        public ?Department $dept,
        public ?PayMethod $payMethod,
        public ?string $serviceId,
        public EyeSide|string|null $eyeSide,
        public float $netAmount,
        public bool $isFirstPayment = true,
    ) {}

    public static function for(Doctor $doctor, object $booking, float $netAmount, bool $isFirstPayment = true): self
    {
        return new self(
            doctor: $doctor,
            bookingId: $booking->id,
            dept: $booking->dept instanceof BackedEnum ? $booking->dept : Department::tryFrom((string) $booking->dept),
            payMethod: $booking->pay_method instanceof BackedEnum ? $booking->pay_method : PayMethod::tryFrom((string) $booking->pay_method),
            serviceId: $booking->service_id ?? null,
            eyeSide: $booking->eye_side ?? null,
            netAmount: $netAmount,
            isFirstPayment: $isFirstPayment,
        );
    }

    public function isDept(Department ...$depts): bool
    {
        return in_array($this->dept, $depts, true);
    }
}
