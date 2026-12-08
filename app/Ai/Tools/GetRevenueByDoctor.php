<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\DashboardService;
use Stringable;

class GetRevenueByDoctor implements RequiresPermission, Tool
{
    use AuthorizesTool;

    public function permissions(): array
    {
        return ['reports.financial'];
    }

    public function description(): Stringable|string
    {
        return 'Return revenue and case counts grouped by doctor for an optional date range. Defaults to the current month.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $rows = app(DashboardService::class)->revenueByDoctor(
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        return json_encode(array_map(fn (object $row): array => [
            'doctor' => $row->doctor_name,
            'cases' => (int) $row->cases,
            'revenue' => (float) $row->revenue,
        ], $rows), JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->nullable()->description('Start date (YYYY-MM-DD).'),
            'to' => $schema->string()->nullable()->description('End date (YYYY-MM-DD).'),
        ];
    }
}
