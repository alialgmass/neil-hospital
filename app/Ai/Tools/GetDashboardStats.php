<?php

namespace App\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\DashboardService;
use Stringable;

class GetDashboardStats implements Tool
{
    public function description(): Stringable|string
    {
        return 'Return today\'s booking statistics, treasury balance, low-stock count and today\'s queue size. Use this for broad "how are we doing today" questions.';
    }

    public function handle(Request $request): Stringable|string
    {
        $dashboard = app(DashboardService::class);

        return json_encode([
            'today' => $dashboard->todayStats(),
            'treasury' => $dashboard->treasuryBalance(),
            'low_stock_count' => $dashboard->lowStockCount(),
            'queue_count' => $dashboard->todayQueue()->count(),
        ], JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
