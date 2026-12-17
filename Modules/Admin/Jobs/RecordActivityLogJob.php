<?php

namespace Modules\Admin\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;
use Modules\Admin\Models\ActivityLog;

/**
 * Writes one activity-log row off the request path. Who/when/where are
 * captured at dispatch time, so a delayed worker still records the real
 * actor, IP and time. Dispatched after commit: rolled-back work is not logged.
 */
class RecordActivityLogJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    /**
     * @param  array{user_id: int|null, user_name: string|null, action: string, module: string, record_id: string|null, description: string|null, old_values: array<string, mixed>|null, new_values: array<string, mixed>|null, ip_address: string|null, created_at: string}  $entry
     */
    public function __construct(public array $entry)
    {
        $this->afterCommit();
        $this->onQueue(config('activity-log.queue'));
    }

    /**
     * Build the job for the authenticated user and current request.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public static function forCurrentRequest(
        string $action,
        string $module,
        ?string $recordId = null,
        ?string $description = null,
        ?array $oldValues = null,
        ?array $newValues = null,
    ): self {
        $user = Auth::user();

        return new self([
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'action' => $action,
            'module' => $module,
            'record_id' => $recordId,
            'description' => $description,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => Request::ip(),
            'created_at' => now()->toDateTimeString(),
        ]);
    }

    public function handle(): void
    {
        (new ActivityLog)->forceFill($this->entry)->save();
    }
}
