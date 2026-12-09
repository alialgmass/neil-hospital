<?php

namespace Modules\Doctor\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Doctor\Enums\DoctorPaymentMethod;

class RecordDoctorPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'doctor_id' => ['required', 'string', 'exists:doctors,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date', 'after_or_equal:period_from'],
            'paid_at' => ['required', 'date'],
            'method' => ['required', Rule::enum(DoctorPaymentMethod::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'request_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
