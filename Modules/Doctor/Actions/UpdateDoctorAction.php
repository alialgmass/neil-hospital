<?php

namespace Modules\Doctor\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Admin\Services\ActivityLogService;
use Modules\Doctor\Models\Doctor;

class UpdateDoctorAction
{
    public function __construct(
        private readonly ActivityLogService $activityLogService,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
    ) {}

    public function execute(Doctor $doctor, array $data): Doctor
    {
        $services = $data['services'] ?? null;
        $delegationServices = $data['delegation_services'] ?? null;
        unset($data['services'], $data['delegation_services']);

        DB::transaction(function () use ($doctor, $data, $services, $delegationServices): void {
            $doctor->update($data);

            if ($services !== null) {
                $doctor->syncServiceFees($services);
            }

            if ($delegationServices !== null) {
                $doctor->syncDelegationFees($delegationServices);
            }

            // The claims screen prices every case from the live fees — keep
            // the accrued dues in the ledger in step with a fee change.
            $this->syncBookingDoctorDues->resyncForDoctor($doctor->id);
            $this->syncBookingDoctorDues->resyncPendingEntitlementsForDoctor($doctor->id);
        });

        $this->activityLogService->log(
            action: 'update',
            module: 'doctors',
            recordId: $doctor->id,
            description: "تعديل بيانات الطبيب: {$doctor->name}",
            newValues: $data,
        );

        return $doctor->fresh();
    }
}
