<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\DashboardService;
use Stringable;

class GetTreasuryBalance implements RequiresPermission, Tool
{
    use AuthorizesTool;

    public function permissions(): array
    {
        return ['treasury.view'];
    }

    public function description(): Stringable|string
    {
        return 'Return total treasury inflow, outflow and current balance for an optional date range.';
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

        $balance = app(DashboardService::class)->treasuryBalance(
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        return json_encode($balance, JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->nullable()->description('Start date (YYYY-MM-DD).'),
            'to' => $schema->string()->nullable()->description('End date (YYYY-MM-DD).'),
        ];
    }
}
