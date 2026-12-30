<?php

namespace Modules\Booking\Http\Requests;

use App\Enums\AnalysisType;
use App\Enums\KinshipDegree;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Admin\Enums\SystemModule;
use Modules\Booking\Models\Service;
use Modules\Booking\Services\BookingPriceResolver;
use Modules\Doctor\Rules\InsuranceDoctorFeeIsSet;
use Modules\Surgery\Services\SurgeryService;

class StoreBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('booking.create') ?? false;
    }

    /**
     * The booking price is decided server-side by BookingPriceResolver: the
     * catalog / insurance price-list price, or the price typed by a user
     * allowed to edit prices.
     *
     * Labs bookings may select several services at once (service_ids); the
     * price is then the sum of each service's price, and service_id/
     * service_name are filled with the first/combined values purely for
     * backward-compat display on screens that still read the single columns.
     */
    protected function prepareForValidation(): void
    {
        if (blank($this->input('visit_time'))) {
            $this->merge(['visit_time' => now()->format('H:i')]);
        }

        $resolver = app(BookingPriceResolver::class);

        // A self-paid booking never carries an insurer or an insurer's share.
        if ($resolver->isSelfPay($this->input('pay_method'))) {
            $this->merge(['ins_company_id' => null, 'ins_amount' => 0]);
        }

        $resolved = $resolver->resolve($this->all(), $this->canEditPrices());

        if ($resolved['services'] !== []) {
            $lines = $resolved['services'];

            $this->merge([
                'services' => $lines,
                'price' => $resolved['price'],
                'service_id' => $lines[0]['service_id'] ?? null,
                'service_name' => implode('، ', array_column($lines, 'service_name')),
            ]);

            return;
        }

        // Only Labs bookings persist multi-service line items — never trust a
        // client-supplied `services` array for any other department.
        $this->merge(['services' => []]);

        $this->mergeServiceName();

        // Nothing to price from and no right to type a price: free of charge.
        $this->merge(['price' => $resolved['price'] ?? 0.0]);
    }

    /**
     * The service name is taken from the selected service, never from the
     * client — a form opened prefilled (e.g. from a call-center pre-booking)
     * submits the service id without its name.
     */
    private function mergeServiceName(): void
    {
        $serviceId = $this->input('service_id');

        if (blank($serviceId) || ! is_string($serviceId)) {
            return;
        }

        $name = Service::whereKey($serviceId)->value('name');

        if ($name !== null) {
            $this->merge(['service_name' => $name]);
        }
    }

    /**
     * Typing or overriding a booking price needs its own permission.
     */
    private function canEditPrices(): bool
    {
        return $this->user()?->can('booking.edit_prices') ?? false;
    }

    /**
     * The discount and the insurer's share together never exceed the price.
     */
    private function deductionsWithinPrice(string $attribute, mixed $value, Closure $fail): void
    {
        $deductions = (float) $this->input('discount') + (float) $this->input('ins_amount');

        if (round($deductions, 2) > round((float) $value, 2)) {
            $fail('مجموع الخصم ونصيب التأمين لا يجب أن يتجاوز السعر.');
        }
    }

    public function rules(): array
    {
        return [
            'patient_name' => ['required', 'string', 'max:150'],
            'patient_phone' => ['nullable', 'string', 'max:20'],
            'patient_address' => ['nullable', 'string', 'max:255'],
            'patient_age' => ['nullable', 'integer', 'min:0', 'max:150'],
            'national_id' => ['nullable', 'string', 'max:20'],
            'gender' => ['nullable', 'in:male,female'],
            'kinship_degree' => ['nullable', Rule::in(array_column(KinshipDegree::cases(), 'value'))],
            'dept' => ['required', Rule::in(SystemModule::enabledDeptValues())],
            'service_id' => ['nullable', 'required_with:ins_company_id', 'required_if:pay_method,insurance', 'exists:services,id'],
            'service_name' => ['nullable', 'string', 'max:200'],
            'service_ids' => ['nullable', 'array'],
            'service_ids.*' => ['string', 'distinct', 'exists:services,id'],
            'services' => ['nullable', 'array'],
            'doctor_id' => ['nullable', 'exists:doctors,id', new InsuranceDoctorFeeIsSet],
            'ins_company_id' => ['nullable', 'required_if:pay_method,insurance', 'exists:insurance_companies,id'],
            'visit_date' => ['required', 'date'],
            'visit_time' => ['nullable', 'date_format:H:i'],
            'price' => ['nullable', 'numeric', 'min:0', $this->deductionsWithinPrice(...)],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'ins_amount' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'pay_method' => ['nullable', 'in:cash,card,transfer,insurance,contract'],
            'pay_status' => ['nullable', 'in:unpaid,partial,paid'],
            'visit_note' => ['nullable', 'string', 'max:2000'],
            'bed_id' => [
                'nullable',
                'required_if:dept,surgery,lasik',
                'exists:or_beds,id',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $service = app(SurgeryService::class);
                        if (! $service->isBedAvailable($value, $this->visit_date)) {
                            $fail('هذا السرير مشغول في التاريخ المحدد أو يوجد به مريض حالياً.');
                        }
                    }
                },
            ],
            'eye_side' => ['required', 'in:OD,OS,OU'],
            'analysis_type' => ['nullable', Rule::in(array_column(AnalysisType::cases(), 'value'))],
            'analysis_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'patient_name.required' => 'اسم المريض مطلوب.',
            'patient_name.max' => 'اسم المريض يجب ألا يتجاوز 150 حرفاً.',
            'patient_phone.max' => 'رقم الهاتف يجب ألا يتجاوز 20 رقماً.',
            'patient_age.integer' => 'السن يجب أن يكون رقماً صحيحاً.',
            'patient_age.min' => 'السن يجب أن يكون 0 على الأقل.',
            'patient_age.max' => 'السن يجب ألا يتجاوز 150.',
            'national_id.max' => 'الرقم القومي يجب ألا يتجاوز 20 رقماً.',
            'gender.in' => 'الجنس غير صالح.',
            'kinship_degree.in' => 'درجة القرابة غير صالحة.',
            'dept.required' => 'القسم مطلوب.',
            'dept.in' => 'القسم المحدد غير صالح.',
            'service_id.exists' => 'الخدمة المحددة غير موجودة.',
            'service_id.required_with' => 'يجب تحديد الخدمة عند اختيار شركة تأمين.',
            'service_name.max' => 'اسم الخدمة يجب ألا يتجاوز 200 حرف.',
            'doctor_id.exists' => 'الطبيب المحدد غير موجود.',
            'ins_company_id.exists' => 'شركة التأمين المحددة غير موجودة.',
            'ins_company_id.required_if' => 'شركة التأمين مطلوبة عند اختيار طريقة الدفع بالتأمين.',
            'service_id.required_if' => 'الخدمة مطلوبة عند اختيار طريقة الدفع بالتأمين.',
            'visit_date.required' => 'تاريخ الزيارة مطلوب.',
            'visit_date.date' => 'تاريخ الزيارة غير صالح.',
            'visit_time.date_format' => 'وقت الزيارة يجب أن يكون بصيغة HH:MM.',
            'price.numeric' => 'السعر يجب أن يكون رقماً.',
            'price.min' => 'السعر يجب أن يكون 0 على الأقل.',
            'discount.numeric' => 'الخصم يجب أن يكون رقماً.',
            'discount.min' => 'الخصم يجب أن يكون 0 على الأقل.',
            'ins_amount.numeric' => 'مبلغ التأمين يجب أن يكون رقماً.',
            'ins_amount.min' => 'مبلغ التأمين يجب أن يكون 0 على الأقل.',
            'paid_amount.numeric' => 'المبلغ المدفوع يجب أن يكون رقماً.',
            'paid_amount.min' => 'المبلغ المدفوع يجب أن يكون 0 على الأقل.',
            'pay_method.in' => 'طريقة الدفع غير صالحة.',
            'pay_status.in' => 'حالة الدفع غير صالحة.',
            'visit_note.max' => 'الملاحظات يجب ألا تتجاوز 2000 حرف.',
            'bed_id.required_if' => 'رقم السرير مطلوب لأقسام العمليات والليزك.',
            'bed_id.exists' => 'السرير المحدد غير موجود.',
            'eye_side.required' => 'يجب تحديد جانب العين.',
            'eye_side.in' => 'جانب العين غير صالح.',
            'analysis_type.in' => 'نوع التحليل يجب أن يكون Negative أو Positive.',
            'analysis_notes.max' => 'ملاحظات التحليل يجب ألا تتجاوز 500 حرف.',
        ];
    }
}
