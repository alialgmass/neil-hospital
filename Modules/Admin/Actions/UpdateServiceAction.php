<?php

namespace Modules\Admin\Actions;

use Modules\Admin\Services\ActivityLogService;
use Modules\Booking\Models\Service;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;

class UpdateServiceAction
{
    public function __construct(
        private readonly ActivityLogService $activityLogService,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
    ) {}

    public function execute(Service $service, array $data): Service
    {
        $service->update($data);
        $feesChanged = $service->wasChanged(['default_dr_fee', 'dev_treasury_fee', 'price', 'center_type', 'center_val']);
        $this->computeShares($service->fresh());
        $service->refresh();

        // The claims screen prices every case from the live fees — re-post
        // the cases not yet settled so the ledger follows the change.
        if ($feesChanged) {
            $this->syncBookingDoctorDues->resyncForService($service->id);
        }

        $this->activityLogService->log(
            action: 'update',
            module: 'services',
            recordId: $service->id,
            description: "تعديل خدمة: {$service->name}",
            newValues: $data,
        );

        return $service;
    }

    /**
     * Splits the configured price into the hospital's center cut only — the
     * doctor's fee is never derived from the service price/center split.
     * It comes exclusively from the Doctors module (per-doctor per-service
     * fee, falling back to the service's default_dr_fee — see
     * SyncDoctorEntitlementAction::resolveFee()).
     */
    private function computeShares(Service $service): void
    {
        $price = (float) $service->price;
        $centerShare = $service->center_type === 'pct'
            ? round($price * ($service->center_val / 100), 2)
            : (float) $service->center_val;

        $service->update(['center_share' => $centerShare]);
    }
}
