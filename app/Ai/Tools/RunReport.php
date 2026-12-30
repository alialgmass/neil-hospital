<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\ReportingService;
use Stringable;
use Throwable;

class RunReport implements RequiresPermission, Tool
{
    use AuthorizesTool;

    /**
     * Each report and the permission its page requires.
     *
     * @var array<string, string>
     */
    private const REPORTS = [
        'dept_revenue' => 'reports.financial',
        'cases' => 'reports.clinical',
        'doctor_claims' => 'reports.financial',
        'doctor_payments' => 'reports.financial',
        'labs_insurance_doctor_dues' => 'reports.financial',
        'insurance_claims' => 'reports.financial',
        'profit_loss' => 'reports.financial',
        'expense_analysis' => 'reports.financial',
        'cost_center_profitability' => 'reports.financial',
        'inventory_movement' => 'inventory.view',
        'purchase_prices' => 'inventory.view',
        'hr_attendance' => 'hr.view',
        'hr_leaves' => 'hr.view',
    ];

    private const ROW_LIMIT = 50;

    public function permissions(): array
    {
        return array_values(array_unique(self::REPORTS));
    }

    public function description(): Stringable|string
    {
        return 'Run one of the hospital reports and return a row-limited result. Reports: '.implode(', ', array_keys(self::REPORTS)).'. '
            .'doctor_claims = each doctor\'s dues summary for the period (use doctor_id for one doctor; for one doctor\'s detailed statement prefer GetDoctorDues). '
            .'doctor_payments = payments made to doctors. labs_insurance_doctor_dues = lab insurance cases and whether each doctor due is recognised yet.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'report' => ['required', 'string', 'in:'.implode(',', array_keys(self::REPORTS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'dept' => ['nullable', 'string', 'in:'.implode(',', array_map(fn (Department $d) => $d->value, Department::cases()))],
            'doctor_id' => ['nullable', 'string', 'exists:doctors,id'],
        ]);

        if (! $this->userCan(self::REPORTS[$data['report']])) {
            return $this->error('ليس لديك صلاحية لعرض هذا التقرير.');
        }

        $from = $data['from'] ?? today()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $doctorId = $data['doctor_id'] ?? null;

        $service = app(ReportingService::class);

        try {
            $result = match ($data['report']) {
                'dept_revenue' => $service->deptRevenue($from, $to),
                'cases' => $service->cases($from, $to, $data['dept'] ?? null),
                'doctor_claims' => $service->doctorClaims($from, $to, $doctorId),
                'doctor_payments' => $service->doctorPayments($from, $to, $doctorId),
                'labs_insurance_doctor_dues' => $service->labsInsuranceDoctorDues($from, $to, $doctorId),
                'insurance_claims' => $service->insuranceClaims($from, $to),
                'profit_loss' => $service->profitLoss($from, $to),
                'expense_analysis' => $service->expenseAnalysis($from, $to),
                'cost_center_profitability' => $service->costCenterProfitability($from, $to),
                'inventory_movement' => $service->inventoryMovement($from, $to),
                'purchase_prices' => $service->purchasePrices($from, $to),
                'hr_attendance' => $service->hrAttendance($from, $to),
                'hr_leaves' => $service->hrLeaves($from, $to),
            };
        } catch (Throwable $e) {
            return $this->failed($e, 'تعذّر تشغيل التقرير.');
        }

        return $this->json(['report' => $data['report'], ...$this->limit($result)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'report' => $schema->string()->required()->enum(array_keys(self::REPORTS)),
            'from' => $schema->string()->nullable()->description('Start date (YYYY-MM-DD). Defaults to the first day of the current month.'),
            'to' => $schema->string()->nullable()->description('End date (YYYY-MM-DD). Defaults to today.'),
            'dept' => $schema->string()->nullable()->enum(array_map(fn (Department $d) => $d->value, Department::cases()))->description('Department filter for the cases report.'),
            'doctor_id' => $schema->string()->nullable()->description('Doctor ULID filter for doctor_claims, doctor_payments and labs_insurance_doctor_dues (from ListOptions type=doctors).'),
        ];
    }

    /**
     * Keep report payloads small enough for the model context window.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function limit(array $result): array
    {
        foreach (['rows', 'revenues', 'expenses', 'byItem', 'bySource'] as $key) {
            if (isset($result[$key]) && is_array($result[$key]) && count($result[$key]) > self::ROW_LIMIT) {
                $result[$key.'_total'] = count($result[$key]);
                $result[$key.'_truncated'] = true;
                $result[$key] = array_slice($result[$key], 0, self::ROW_LIMIT);
            }
        }

        return $result;
    }
}
