<?php

namespace App\Http\Requests;

use App\Enums\DemoRequestIntent;
use App\Enums\OrganizationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDemoRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone' => strtr($this->string('phone')->toString(), array_combine(
                ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
                ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            )),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'locale' => ['required', 'in:ar,en'],
            'intent' => ['required', Rule::enum(DemoRequestIntent::class)],
            'full_name' => ['required', 'string', 'max:120'],
            'organization_name' => ['required', 'string', 'max:160'],
            'job_title' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s().-]{7,}$/'],
            'email' => ['required', 'string', 'email', 'max:160'],
            'organization_type' => ['required', Rule::enum(OrganizationType::class)],
            'message' => ['nullable', 'string', 'max:2000'],
            // Hidden from people; only bots fill it in.
            'website' => ['prohibited'],
        ];
    }

    /**
     * One message per field, in the language of the page it was sent from.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = $this->input('locale') === 'en'
            ? [
                'full_name' => 'Enter your full name.',
                'organization_name' => 'Enter the hospital or organization name.',
                'job_title' => 'Enter your job title.',
                'phone' => "Enter a valid phone number, for example +966\u{A0}50\u{A0}123\u{A0}4567.",
                'email' => 'Enter a valid email address, for example name@hospital.com.',
                'organization_type' => 'Choose the organization type.',
                'message' => 'Keep the message under 2,000 characters.',
            ]
            : [
                'full_name' => 'اكتب اسمك الكامل.',
                'organization_name' => 'اكتب اسم المستشفى أو المؤسسة.',
                'job_title' => 'اكتب المسمى الوظيفي.',
                'phone' => "اكتب رقم هاتف صحيحًا، مثل \u{2066}+966\u{A0}50\u{A0}123\u{A0}4567\u{2069}.",
                'email' => 'اكتب بريدًا إلكترونيًا صحيحًا، مثل name@hospital.com.',
                'organization_type' => 'اختر نوع المؤسسة.',
                'message' => 'اجعل الرسالة أقل من 2000 حرف.',
            ];

        return collect($messages)
            ->mapWithKeys(fn (string $message, string $field): array => ["{$field}.*" => $message])
            ->all();
    }
}
