<?php

namespace Modules\Admin\Services;

use Modules\Admin\Jobs\RecordActivityLogJob;

class ActivityLogService
{
    /**
     * Queue an activity event for writing to the activity log.
     */
    public function log(
        string $action,
        string $module,
        ?string $recordId = null,
        ?string $description = null,
        array $oldValues = [],
        array $newValues = [],
    ): void {
        dispatch(RecordActivityLogJob::forCurrentRequest(
            $action,
            $module,
            $recordId,
            $description,
            $oldValues ?: null,
            $newValues ?: null,
        ));
    }
}
