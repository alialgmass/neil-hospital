<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Concerns\ResolvesDoctor;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Doctor\Enums\DelegationRole;
use Modules\Doctor\Services\DoctorClaimsService;
use Stringable;
use Throwable;

class GetDoctorDues implements RequiresPermission, Tool
{
    use AuthorizesTool, ResolvesDoctor;

    private const ROW_LIMIT = 30;

    public function permissions(): array
    {
        return ['drpayments.view'];
    }

    public function description(): Stringable|string
    {
        return 'One doctor\'s dues statement (مستحقات الطبيب) for a period — exactly what the doctor-claims screen shows: '
            .'gross dues, debt deducted, total dues, already paid, net still due (negative = the doctor owes the hospital), the most that may be paid now (payable), a breakdown by department, the newest cases with each case\'s share, and the payments made. '
            .'Identify the doctor by doctor_id or doctor_name. Defaults to the current month.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'doctor_id' => ['nullable', 'string'],
            'doctor_name' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $doctor = $this->resolveDoctor($data['doctor_id'] ?? null, $data['doctor_name'] ?? null);

        if (is_string($doctor)) {
            return $doctor;
        }

        $from = $data['from'] ?? today()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();

        try {
            $claims = app(DoctorClaimsService::class)->calculateClaims($doctor->id, $from, $to);
            $limits = app(DoctorClaimsService::class)->payable($doctor->id, $from, $to);
        } catch (Throwable $e) {
            return $this->failed($e, 'تعذّر حساب مستحقات الطبيب.');
        }

        $rows = collect($claims['rows']);

        $byDepartment = $rows->groupBy('dept')
            ->map(fn ($cases, $dept): array => [
                'department' => Department::tryFrom((string) $dept)?->label() ?? $dept,
                'cases' => $cases->count(),
                'dues' => round((float) $cases->sum('dr_share'), 2),
            ])
            ->sortByDesc('dues')
            ->values()
            ->all();

        $cases = $rows->sortByDesc('date')->take(self::ROW_LIMIT)->map(fn (array $row): array => array_filter([
            'file_no' => $row['file_no'],
            'patient_name' => $row['patient_name'],
            'date' => $row['date'],
            'department' => Department::tryFrom((string) $row['dept'])?->label() ?? $row['dept'],
            'service' => $row['service'],
            'paid' => $row['paid'],
            'doctor_share' => $row['dr_share'],
            'debt' => ($row['debt_incurred'] ?? 0) > 0 ? $row['debt_incurred'] : null,
            'delegated_to_others' => ($row['delegated_total'] ?? 0) > 0 ? $row['delegated_total'] : null,
            'role' => isset($row['role']) ? (DelegationRole::tryFrom((string) $row['role'])?->label() ?? $row['role']) : null,
            'insurance' => $row['is_insurance'] ? true : null,
        ], fn (mixed $value): bool => $value !== null))->values()->all();

        return $this->json([
            'doctor' => ['id' => $doctor->id, 'name' => $doctor->name, 'fee_type' => $doctor->fee_type?->label()],
            'period' => ['from' => $from, 'to' => $to],
            'cases_count' => $rows->count(),
            'gross_dues' => $claims['gross_claims'],
            'debt_deducted' => $claims['debt_deducted'],
            'total_dues' => $claims['total_claims'],
            'paid_amount' => $claims['paid_amount'],
            'net_due' => $claims['net_due'],
            'owed_to_hospital' => max(0.0, -$claims['net_due']),
            'overall_net_due' => $limits['overall_net_due'],
            'payable' => $limits['payable'],
            'by_department' => $byDepartment,
            'cases' => $cases,
            'cases_truncated' => $rows->count() > self::ROW_LIMIT,
            'payments' => $claims['payments'],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'doctor_id' => $schema->string()->nullable()->description('Doctor ULID (from ListOptions type=doctors).'),
            'doctor_name' => $schema->string()->nullable()->description('Doctor name or part of it, when the ULID is unknown.'),
            'from' => $schema->string()->nullable()->description('Period start (YYYY-MM-DD). Defaults to the first day of the current month.'),
            'to' => $schema->string()->nullable()->description('Period end (YYYY-MM-DD). Defaults to today.'),
        ];
    }
}
