<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Enums\Department;
use App\Enums\EyeSide;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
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
use Modules\Surgery\Models\OrBed;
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
        return 'Create a new patient booking. Requires user approval before it runs. The price comes from the service catalog or the insurer price list; a typed price is only kept for users allowed to edit prices. Every department except the clinic needs a service of that same department, and surgery / lasik also need a free bed (list_options type "beds"), so the case shows on its screen.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $input = $request->all();
        $dept = is_string($input['dept'] ?? null) ? Department::tryFrom($input['dept']) : null;

        $data = $request->validate([
            'patient_name' => ['required', 'string', 'max:255'],
            'dept' => ['required', 'string', 'in:'.implode(',', array_map(fn (Department $d) => $d->value, Department::cases()))],
            'visit_date' => ['required', 'date_format:Y-m-d'],
            'patient_phone' => ['nullable', 'string', 'max:30'],
            'patient_age' => ['nullable', 'integer', 'min:0', 'max:130'],
            'service_id' => [
                Rule::requiredIf(($dept !== null && $dept !== Department::Clinic && blank($input['service_ids'] ?? null))
                    || filled($input['ins_company_id'] ?? null)
                    || ($input['pay_method'] ?? null) === PayMethod::Insurance->value),
                'nullable', 'string', $this->serviceOf($dept),
            ],
            'service_ids' => ['nullable', 'array', Rule::prohibitedIf($dept !== Department::Labs && filled($input['service_ids'] ?? null))],
            'service_ids.*' => ['string', 'distinct', $this->serviceOf($dept)],
            'eye_side' => ['required', Rule::enum(EyeSide::class)],
            'bed_id' => [
                Rule::requiredIf($dept?->usesBeds() ?? false),
                'nullable', 'integer',
                fn (string $attribute, mixed $value, Closure $fail) => OrBed::free()->whereKey($value)->exists()
                    ? null
                    : $fail('السرير غير موجود أو عليه حالة. اختر سريرًا فاضيًا من list_options (beds).'),
            ],
            'doctor_id' => ['nullable', 'string', 'exists:doctors,id', new InsuranceDoctorFeeIsSet],
            'visit_time' => ['nullable', 'date_format:H:i'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'ins_company_id' => ['nullable', 'string', 'exists:insurance_companies,id'],
            'ins_amount' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'pay_method' => ['nullable', 'string', 'in:'.implode(',', array_map(fn (PayMethod $m) => $m->value, PayMethod::cases()))],
            'visit_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'service_id.required' => 'لازم تحديد الخدمة (service_id) عشان الحجز يظهر بخدمته في شاشة القسم.',
            'service_ids.prohibited' => 'اختيار أكثر من خدمة متاح للفحوصات فقط.',
            'eye_side.required' => 'يجب تحديد جانب العين: OD أو OS أو OU.',
            'bed_id.required' => 'رقم السرير مطلوب للعمليات والليزك. اختر سريرًا فاضيًا من list_options (beds).',
        ]);

        $service = filled($data['service_id'] ?? null) ? Service::find($data['service_id']) : null;
        $labsServiceIds = $dept === Department::Labs
            ? (($data['service_ids'] ?? []) ?: array_filter([$service?->id]))
            : [];

        // Priced like the booking form: catalog / insurer price list, and a
        // typed price only for users allowed to edit prices.
        $resolved = app(BookingPriceResolver::class)->resolve([
            'dept' => $data['dept'],
            'service_id' => $service?->id,
            'service_ids' => $labsServiceIds,
            'eye_side' => $data['eye_side'],
            'pay_method' => $data['pay_method'] ?? PayMethod::Cash->value,
            'ins_company_id' => $data['ins_company_id'] ?? null,
            'price' => $data['price'] ?? null,
        ], $this->userCan('booking.edit_prices'));
        $price = (float) ($resolved['price'] ?? 0);
        $lines = $resolved['services'];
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
                'service_id' => $lines[0]['service_id'] ?? $service?->id,
                'service_name' => $lines !== [] ? implode('، ', array_column($lines, 'service_name')) : $service?->name,
                'services' => $lines,
                'eye_side' => $data['eye_side'],
                'bed_id' => ($dept?->usesBeds() ?? false) ? $data['bed_id'] : null,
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
            'service' => $booking->service_name,
            'eye_side' => $booking->eye_side?->value,
            'visit_date' => $booking->visit_date?->toDateString(),
            'price' => (float) $booking->price,
            'pay_status' => $payStatus->label(),
            'status' => (string) $booking->status,
        ], JSON_UNESCAPED_UNICODE);
    }

    /** An active service of the booked department. */
    private function serviceOf(?Department $dept): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($dept): void {
            if (! Service::active()->whereKey($value)->where('dept', $dept?->value)->exists()) {
                $fail('الخدمة المحددة غير موجودة أو لا تتبع القسم المختار.');
            }
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'patient_name' => $schema->string()->required(),
            'dept' => $schema->string()->required()->enum(array_map(fn (Department $d) => $d->value, Department::cases())),
            'visit_date' => $schema->string()->required()->description('Visit date (YYYY-MM-DD).'),
            'patient_phone' => $schema->string()->nullable(),
            'patient_age' => $schema->integer()->nullable()->min(0)->max(130),
            'service_id' => $schema->string()->nullable()->description('Service ULID, from the same department. Required for every department except the clinic, and for insurance. Its name and price are used when price is omitted.'),
            'service_ids' => $schema->array()->items($schema->string())->nullable()->description('Labs only: several service ULIDs in one booking, instead of service_id.'),
            'eye_side' => $schema->string()->required()->enum(array_map(fn (EyeSide $eye) => $eye->value, EyeSide::cases()))->description('OD = right, OS = left, OU = both. It decides the price; ask the user if unknown.'),
            'bed_id' => $schema->integer()->nullable()->description('Required for surgery and lasik: a free bed ID from list_options type "beds".'),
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
