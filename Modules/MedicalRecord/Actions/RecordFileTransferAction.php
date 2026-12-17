<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Database\UniqueConstraintViolationException;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\TrackingEntry;

/**
 * Appends a custody row of the paper file (NIC-MR-FM-27). The time is the
 * server clock; rows are never edited. A replayed idempotency key is a no-op.
 */
class RecordFileTransferAction
{
    public function __construct(private readonly ActivityLogService $activityLog) {}

    /**
     * @param  array{from_location: string, to_location: string, delivered_by_name: string, received_by_name: string, page_count?: int|null, notes?: string|null}  $transfer
     */
    public function execute(Episode $episode, array $transfer, string $idempotencyKey, User $user): TrackingEntry
    {
        $key = "{$episode->id}:{$idempotencyKey}";

        if ($existing = TrackingEntry::query()->where('idempotency_key', $key)->first()) {
            return $existing;
        }

        try {
            $entry = $episode->trackingEntries()->create([
                ...$transfer,
                'moved_at' => now(),
                'created_by' => $user->id,
                'idempotency_key' => $key,
            ]);
        } catch (UniqueConstraintViolationException) {
            return TrackingEntry::query()->where('idempotency_key', $key)->firstOrFail();
        }

        $this->activityLog->log(
            action: 'file_transferred',
            module: 'medical_record',
            recordId: $episode->id,
            description: "نقل الملف الطبي {$episode->file_no}: {$entry->from_location} ← {$entry->to_location} ({$entry->delivered_by_name} ← {$entry->received_by_name})",
        );

        return $entry;
    }
}
