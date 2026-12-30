<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\DashboardService;
use Stringable;

class GetDashboardStats implements RequiresPermission, Tool
{
    use AuthorizesTool;

    public function permissions(): array
    {
        return ['reports.financial', 'reports.clinical', 'booking.view'];
    }

    public function description(): Stringable|string
    {
        return 'Return today\'s booking statistics, treasury balance, low-stock count and today\'s queue size. Use this for broad "how are we doing today" questions.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $dashboard = app(DashboardService::class);

        return $this->json(array_filter([
            'today' => $dashboard->todayStats(),
            'treasury' => $this->userCan('treasury.view') ? $dashboard->treasuryBalance() : null,
            'low_stock_count' => $this->userCan('inventory.view') ? $dashboard->lowStockCount() : null,
            'queue_count' => $dashboard->todayQueueCount(),
        ], fn (mixed $value): bool => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
