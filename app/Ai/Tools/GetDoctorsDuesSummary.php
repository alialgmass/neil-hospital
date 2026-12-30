<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Stringable;
use Throwable;

class GetDoctorsDuesSummary implements RequiresPermission, Tool
{
    use AuthorizesTool;

    public function permissions(): array
    {
        return ['drpayments.view'];
    }

    public function description(): Stringable|string
    {
        return 'All active doctors\' dues (مستحقات الأطباء) for a period, ranked by net amount still due: cases, gross dues, debt deducted, total dues, paid and net due per doctor (negative = the doctor owes the hospital), plus grand totals: net_due sums only what is due to doctors, owed_to_hospital what doctors owe. '
            .'Same figures as the doctor-claims screen. Defaults to the current month. Use GetDoctorDues for one doctor\'s case-by-case statement.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'only_with_dues' => ['nullable', 'boolean'],
        ]);

        $from = $data['from'] ?? today()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $onlyWithDues = (bool) ($data['only_with_dues'] ?? true);

        $claimsService = app(DoctorClaimsService::class);

        try {
            $doctors = Doctor::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(function (Doctor $doctor) use ($claimsService, $from, $to): array {
                    $claims = $claimsService->calculateClaims($doctor->id, $from, $to);

                    return [
                        'doctor_id' => $doctor->id,
                        'doctor' => $doctor->name,
                        'cases' => count($claims['rows']),
                        'gross_dues' => $claims['gross_claims'],
                        'debt_deducted' => $claims['debt_deducted'],
                        'total_dues' => $claims['total_claims'],
                        'paid_amount' => $claims['paid_amount'],
                        'net_due' => $claims['net_due'],
                    ];
                });
        } catch (Throwable $e) {
            return $this->failed($e, 'تعذّر حساب مستحقات الأطباء.');
        }

        $listed = $doctors
            ->when($onlyWithDues, fn ($rows) => $rows->filter(
                fn (array $row): bool => $row['cases'] > 0 || $row['total_dues'] != 0 || $row['paid_amount'] > 0
            ))
            ->sortByDesc('net_due')
            ->values();

        return $this->json([
            'period' => ['from' => $from, 'to' => $to],
            'doctors_count' => $listed->count(),
            'totals' => [
                'cases' => $doctors->sum('cases'),
                'gross_dues' => round($doctors->sum('gross_dues'), 2),
                'debt_deducted' => round($doctors->sum('debt_deducted'), 2),
                'total_dues' => round($doctors->sum('total_dues'), 2),
                'paid_amount' => round($doctors->sum('paid_amount'), 2),
                'net_due' => round($doctors->sum(fn (array $row): float => max($row['net_due'], 0)), 2),
                'owed_to_hospital' => round($doctors->sum(fn (array $row): float => max(-$row['net_due'], 0)), 2),
            ],
            'doctors' => $listed->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->nullable()->description('Period start (YYYY-MM-DD). Defaults to the first day of the current month.'),
            'to' => $schema->string()->nullable()->description('Period end (YYYY-MM-DD). Defaults to today.'),
            'only_with_dues' => $schema->boolean()->nullable()->description('Hide doctors with no cases, dues or payments in the period (default true).'),
        ];
    }
}
