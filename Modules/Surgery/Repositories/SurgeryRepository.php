<?php

namespace Modules\Surgery\Repositories;

use App\Repositories\BaseRepository;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Repositories\Contracts\SurgeryRepositoryInterface;

class SurgeryRepository extends BaseRepository implements SurgeryRepositoryInterface
{
    public function __construct()
    {
        parent::__construct(new Surgery);
    }

    public function paginateByDept(string $dept, ?string $status = null, int $perPage = 20): LengthAwarePaginator
    {
        return Surgery::with([
            'booking:id,patient_name,file_no,service_id,service_name,eye_side,pay_method,ins_company_id,visit_date',
            'booking.insuranceCompany:id,name',
            'booking.doctorDelegations' => fn ($q) => $q->where('status', '!=', 'void'),
            'booking.doctorDelegations.doctor:id,name',
            'surgeon:id,name',
        ])
            // The table's engine has no cascade, so a deleted booking can
            // leave its case behind with no patient and no service.
            ->whereHas('booking')
            ->where('dept', $dept)
            ->when($status, fn ($q) => $q->where('status', $status))
            // A case opened by its booking has no appointment yet: rank it by
            // when it was booked instead of dropping it to the last page.
            ->orderByRaw('COALESCE(scheduled_at, created_at) DESC')
            ->paginate($perPage);
    }

    public function findOrFail(string $id): Surgery
    {
        /** @var Surgery */
        return Surgery::with(['booking', 'surgeon', 'orBed.room'])->findOrFail($id);
    }

    public function create(array $data): Surgery
    {
        return Surgery::create($data);
    }

    public function update(string $id, array $data): Surgery
    {
        $surgery = $this->findOrFail($id);
        $surgery->update($data);

        return $surgery->fresh();
    }

    public function findByBooking(string $bookingId): ?Surgery
    {
        return Surgery::where('booking_id', $bookingId)->first();
    }
}
