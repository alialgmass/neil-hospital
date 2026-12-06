<?php

namespace App\Ai\Tools;

use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Reporting\Services\DashboardService;
use Stringable;

class GetTodayQueue implements Tool
{
    public function description(): Stringable|string
    {
        return 'Return today\'s active booking queue (waiting, confirmed, in progress) ordered by visit time.';
    }

    public function handle(Request $request): Stringable|string
    {
        $rows = app(DashboardService::class)->todayQueue();

        return json_encode($rows->map(fn (object $row): array => [
            'id' => $row->id,
            'file_no' => $row->file_no,
            'patient_name' => $row->patient_name,
            'department' => Department::tryFrom($row->dept)?->label() ?? $row->dept,
            'doctor' => $row->doctor_name,
            'time' => $row->time,
            'status' => $row->status,
            'pay_status' => $row->pay_status,
        ])->all(), JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
