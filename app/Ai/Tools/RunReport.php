<?php

namespace App\Ai\Tools;

use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\ReportingService;
use Stringable;
use Throwable;

class RunReport implements Tool
{
    /**
     * @var array<int, string>
     */
    private const REPORTS = [
        'dept_revenue',
        'cases',
        'doctor_claims',
        'doctor_payments',
        'insurance_claims',
        'profit_loss',
        'expense_analysis',
        'cost_center_profitability',
        'inventory_movement',
        'purchase_prices',
        'hr_attendance',
        'hr_leaves',
    ];

    public function description(): Stringable|string
    {
        return 'Run one of the hospital reports and return a row-limited result. Reports: dept_revenue, cases, doctor_claims, doctor_payments, insurance_claims, profit_loss, expense_analysis, cost_center_profitability, inventory_movement, purchase_prices, hr_attendance, hr_leaves.';
    }

    public function handle(Request $request): Stringable|string
    {
        $data = $request->validate([
            'report' => ['required', 'string', 'in:'.implode(',', self::REPORTS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'dept' => ['nullable', 'string', 'in:'.implode(',', array_map(fn (Department $d) => $d->value, Department::cases()))],
        ]);

        $from = $data['from'] ?? today()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();

        $service = app(ReportingService::class);

        try {
            $result = match ($data['report']) {
                'dept_revenue' => $service->deptRevenue($from, $to),
                'cases' => $service->cases($from, $to, $data['dept'] ?? null),
                'doctor_claims' => $service->doctorClaims($from, $to),
                'doctor_payments' => $service->doctorPayments($from, $to),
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
            return json_encode([
                'report' => $data['report'],
                'error' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        }

        return json_encode($this->limit($result), JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'report' => $schema->string()->required()->enum(self::REPORTS),
            'from' => $schema->string()->nullable()->description('Start date (YYYY-MM-DD).'),
            'to' => $schema->string()->nullable()->description('End date (YYYY-MM-DD).'),
            'dept' => $schema->string()->nullable()->enum(array_map(fn (Department $d) => $d->value, Department::cases())),
        ];
    }

    /**
     * Keep report payloads small enough for the model context window.
     */
    private function limit(array $result): array
    {
        foreach (['rows', 'revenues', 'expenses', 'byItem', 'bySource'] as $key) {
            if (isset($result[$key]) && is_array($result[$key]) && count($result[$key]) > 50) {
                $result[$key.'_total'] = count($result[$key]);
                $result[$key] = array_slice($result[$key], 0, 50);
            }
        }

        return $result;
    }
}
