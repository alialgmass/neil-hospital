<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Actions\CreateBookingAction;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Service;
use Modules\Booking\Services\BookingPriceResolver;
use Modules\Doctor\Rules\InsuranceDoctorFeeIsSet;
use Stringable;
use Throwable;

class CreateBooking implements Approvable, RequiresPermission, Tool
{
    use AuthorizesTool, InteractsWithApprovals;

    public function __construct()
    {
        $this->requireApproval('إنشاء حجز جديد يتطلب موافقة المستخدم.');
    }

    public function permissions(): array
    {
        return ['booking.create'];
    }

    public function description(): Stringable|string
    {
        return 'Create a new patient booking. Requires user approval before it runs. The price comes from the service catalog or the insurer price list; a typed price is only kept for users allowed to edit prices.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'patient_name' => ['required', 'string', 'max:255'],
            'dept' => ['required', 'string', 'in:'.implode(',', array_map(fn (Department $d) => $d->value, Department::cases()))],
            'visit_date' => ['required', 'date_format:Y-m-d'],
            'patient_phone' => ['nullable', 'string', 'max:30'],
            'patient_age' => ['nullable', 'integer', 'min:0', 'max:130'],
            'service_id' => ['nullable', 'string', 'exists:services,id'],
            'doctor_id' => ['nullable', 'string', 'exists:doctors,id', new InsuranceDoctorFeeIsSet],
            'visit_time' => ['nullable', 'date_format:H:i'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'ins_company_id' => ['nullable', 'string', 'exists:insurance_companies,id'],
            'ins_amount' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'pay_method' => ['nullable', 'string', 'in:'.implode(',', array_map(fn (PayMethod $m) => $m->value, PayMethod::cases()))],
            'visit_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $service = filled($data['service_id'] ?? null) ? Service::find($data['service_id']) : null;

        // Priced like the booking form: catalog / insurer price list, and a
        // typed price only for users allowed to edit prices.
        $price = (float) (app(BookingPriceResolver::class)->resolve([
            'dept' => $data['dept'],
            'service_id' => $service?->id,
            'pay_method' => $data['pay_method'] ?? PayMethod::Cash->value,
            'ins_company_id' => $data['ins_company_id'] ?? null,
            'price' => $data['price'] ?? null,
        ], $this->userCan('booking.edit_prices'))['price'] ?? 0);
        $discount = (float) ($data['discount'] ?? 0);
        $insAmount = (float) ($data['ins_amount'] ?? 0);
        $paidAmount = (float) ($data['paid_amount'] ?? 0);
        // Same rule as the booking form: the discount and the insurer's
        // share together never exceed the price.
        if (round($discount + $insAmount, 2) > round($price, 2)) {
            return 'مجموع الخصم ونصيب التأمين لا يجب أن يتجاوز السعر.';
        }

        $net = max(0, $price - $discount - $insAmount);

        $payStatus = match (true) {
            $paidAmount <= 0 => PayStatus::Unpaid,
            $paidAmount >= $net => PayStatus::Paid,
            default => PayStatus::Partial,
        };

        try {
            $booking = app(CreateBookingAction::class)->execute(BookingData::fromArray([
                'patient_name' => $data['patient_name'],
                'dept' => $data['dept'],
                'visit_date' => $data['visit_date'],
                'patient_phone' => $data['patient_phone'] ?? null,
                'patient_age' => $data['patient_age'] ?? null,
                'service_id' => $service?->id,
                'service_name' => $service?->name,
                'doctor_id' => $data['doctor_id'] ?? null,
                'ins_company_id' => $data['ins_company_id'] ?? null,
                'visit_time' => $data['visit_time'] ?? null,
                'price' => $price,
                'discount' => $discount,
                'ins_amount' => $insAmount,
                'paid_amount' => $paidAmount,
                'pay_method' => $data['pay_method'] ?? PayMethod::Cash->value,
                'pay_status' => $payStatus->value,
                'visit_note' => $data['visit_note'] ?? null,
            ]), (int) (auth()->id() ?? 0));
        } catch (Throwable $e) {
            return $this->failed($e);
        }

        return json_encode([
            'id' => $booking->id,
            'file_no' => $booking->file_no,
            'patient_name' => $booking->patient_name,
            'dept' => $booking->dept->label(),
            'visit_date' => $booking->visit_date?->toDateString(),
            'price' => (float) $booking->price,
            'pay_status' => $payStatus->label(),
            'status' => (string) $booking->status,
        ], JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'patient_name' => $schema->string()->required(),
            'dept' => $schema->string()->required()->enum(array_map(fn (Department $d) => $d->value, Department::cases())),
            'visit_date' => $schema->string()->required()->description('Visit date (YYYY-MM-DD).'),
            'patient_phone' => $schema->string()->nullable(),
            'patient_age' => $schema->integer()->nullable()->min(0)->max(130),
            'service_id' => $schema->string()->nullable()->description('Service ULID. Its name and price are used when price is omitted.'),
            'doctor_id' => $schema->string()->nullable()->description('Doctor ULID.'),
            'visit_time' => $schema->string()->nullable()->description('Visit time (HH:MM).'),
            'price' => $schema->number()->nullable()->min(0),
            'discount' => $schema->number()->nullable()->min(0),
            'ins_company_id' => $schema->string()->nullable()->description('Insurance company ULID.'),
            'ins_amount' => $schema->number()->nullable()->min(0),
            'paid_amount' => $schema->number()->nullable()->min(0),
            'pay_method' => $schema->string()->nullable()->enum(array_map(fn (PayMethod $m) => $m->value, PayMethod::cases())),
            'visit_note' => $schema->string()->nullable(),
        ];
    }
}
