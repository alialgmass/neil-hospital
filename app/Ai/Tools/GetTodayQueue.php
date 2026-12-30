<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\DashboardService;
use Stringable;

class GetTodayQueue implements RequiresPermission, Tool
{
    use AuthorizesTool;

    private const LIMIT = 30;

    public function permissions(): array
    {
        return ['booking.view'];
    }

    public function description(): Stringable|string
    {
        return 'Return today\'s active booking queue (waiting, confirmed, in progress) ordered by visit time, with the full queue size.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $dashboard = app(DashboardService::class);
        $rows = $dashboard->todayQueue(self::LIMIT);
        $total = $rows->count() < self::LIMIT ? $rows->count() : $dashboard->todayQueueCount();

        return $this->json([
            'total' => $total,
            'truncated' => $total > $rows->count(),
            'queue' => $rows->map(fn (object $row): array => [
                'id' => $row->id,
                'file_no' => $row->file_no,
                'patient_name' => $row->patient_name,
                'department' => Department::tryFrom($row->dept)?->label() ?? $row->dept,
                'doctor' => $row->doctor_name,
                'time' => $row->time,
                'status' => $row->status,
                'pay_status' => $row->pay_status,
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
