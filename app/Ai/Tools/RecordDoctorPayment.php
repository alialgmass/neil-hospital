<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Doctor\Actions\RecordDoctorPaymentAction;
use Modules\Doctor\Enums\DoctorPaymentMethod;
use Modules\Doctor\Models\Doctor;
use Stringable;
use Throwable;

class RecordDoctorPayment implements Approvable, RequiresPermission, Tool
{
    use AuthorizesTool, InteractsWithApprovals;

    public function __construct()
    {
        $this->requireApproval('صرف مستحقات لطبيب يتطلب موافقة المستخدم.');
    }

    public function permissions(): array
    {
        return ['drpayments.write'];
    }

    public function description(): Stringable|string
    {
        return 'Record a payment of dues to a doctor (صرف مستحقات), posted to the ledger like the doctor-claims screen. Requires user approval before it runs. '
            .'Check the net due first with GetDoctorDues for the same period.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'doctor_id' => ['required', 'string', 'exists:doctors,id'],
            'amount' => ['required', 'numeric', 'min:0'],
            'period_from' => ['nullable', 'date_format:Y-m-d'],
            'period_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:period_from'],
            'paid_at' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', 'string', 'in:'.implode(',', array_column(DoctorPaymentMethod::cases(), 'value'))],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $payment = app(RecordDoctorPaymentAction::class)->execute([
                'doctor_id' => $data['doctor_id'],
                'amount' => $data['amount'],
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'paid_at' => $data['paid_at'] ?? today()->toDateString(),
                'method' => $data['method'] ?? DoctorPaymentMethod::Cash->value,
                'notes' => $data['notes'] ?? null,
            ], capAtNetDue: true);
        } catch (Throwable $e) {
            return $this->failed($e, 'تعذّر تسجيل الدفعة.');
        }

        return $this->json([
            'id' => $payment->id,
            'doctor' => Doctor::whereKey($data['doctor_id'])->value('name'),
            'amount' => (float) $payment->amount,
            'paid_at' => $payment->paid_at?->toDateString(),
            'method' => DoctorPaymentMethod::tryFrom((string) ($data['method'] ?? DoctorPaymentMethod::Cash->value))?->label(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'doctor_id' => $schema->string()->required()->description('Doctor ULID (from ListOptions type=doctors).'),
            'amount' => $schema->number()->required()->min(0)->description('Payout amount. 0 only to book a period\'s doctor debt when it ate the whole dues (period_from/period_to required).'),
            'period_from' => $schema->string()->nullable()->description('Start of the dues period being paid (YYYY-MM-DD).'),
            'period_to' => $schema->string()->nullable()->description('End of the dues period being paid (YYYY-MM-DD).'),
            'paid_at' => $schema->string()->nullable()->description('Payment date (YYYY-MM-DD). Defaults to today.'),
            'method' => $schema->string()->nullable()->enum(array_column(DoctorPaymentMethod::cases(), 'value')),
            'notes' => $schema->string()->nullable(),
        ];
    }
}
