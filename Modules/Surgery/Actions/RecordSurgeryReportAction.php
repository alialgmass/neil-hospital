<?php

namespace Modules\Surgery\Actions;

use App\Services\ActivityLogService;
use Modules\Booking\Actions\EnsureBookingIsPaidAction;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Repositories\Contracts\SurgeryRepositoryInterface;
use Modules\Surgery\Services\SurgeryService;
use Modules\Surgery\States\CompletedState;

class RecordSurgeryReportAction
{
    public function __construct(
        private readonly SurgeryRepositoryInterface $surgeryRepository,
        private readonly SurgeryService $surgeryService,
        private readonly ActivityLogService $activityLog,
        private readonly EnsureBookingIsPaidAction $ensureBookingIsPaid,
        private readonly UpdateSurgeryStatusAction $updateSurgeryStatus,
    ) {}

    /**
     * The report ends the case, and its booking with it, so the doctor's dues
     * are posted. On a booking that can't be completed yet (unpaid) the report
     * is saved and the case stays open.
     */
    public function execute(string $surgeryId, array $report): Surgery
    {
        $existing = $this->surgeryRepository->findOrFail($surgeryId);

        $surgery = $this->surgeryRepository->update($surgeryId, [
            'op_report' => $report['op_report'] ?? null,
            'post_op_notes' => $report['post_op_notes'] ?? null,
            'complications' => $report['complications'] ?? null,
        ]);

        $blocker = $existing->booking !== null && ! $existing->booking->isCompleted()
            ? $this->ensureBookingIsPaid->blockerFor($existing->booking)
            : null;

        if ($blocker !== null) {
            session()->flash('warning', 'تم حفظ التقرير، لكن العملية لسه مفتوحة: '.$blocker);
        } else {
            $this->surgeryRepository->update($surgeryId, ['status' => CompletedState::$name, 'ended_at' => now()]);

            if ($existing->or_bed_id) {
                $this->surgeryService->markBedAvailable($existing->or_bed_id);
            }

            $surgery = $this->updateSurgeryStatus->execute($surgeryId, CompletedState::$name);
        }

        $this->activityLog->log(
            action: 'report_recorded',
            module: $surgery->dept->value,
            recordId: $surgeryId,
            description: "تسجيل تقرير العملية: {$surgeryId}",
        );

        return $surgery;
    }
}
