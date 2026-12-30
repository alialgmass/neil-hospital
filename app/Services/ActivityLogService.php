<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Modules\Admin\Jobs\RecordActivityLogJob;
use Modules\Admin\Models\ActivityLog;

class ActivityLogService
{
    public function log(
        string $action,
        string $module,
        ?string $recordId = null,
        ?string $description = null,
        ?array $oldValues = null,
        ?array $newValues = null,
    ): void {
        dispatch(RecordActivityLogJob::forCurrentRequest($action, $module, $recordId, $description, $oldValues, $newValues));
    }

    /**
     * Activity logs live on their own connection, so the user's name comes
     * from the user_name snapshot rather than a join on users.
     */
    public function list(array $filters = [], int $perPage = 50)
    {
        return ActivityLog::query()->toBase()
            ->when($filters['module'] ?? null, fn ($q, $v) => $q->where('module', $v))
            ->when($filters['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where('description', 'like', "%{$v}%"))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function getModules()
    {
        return ActivityLog::query()->toBase()->distinct()->orderBy('module')->pluck('module');
    }

    public function getUsers()
    {
        return DB::table('users')->select('id', 'name')->orderBy('name')->get();
    }
}
