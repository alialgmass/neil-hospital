<?php

namespace Modules\Inventory\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Booking\Actions\ResyncServiceAccountingAction;
use Modules\Inventory\Enums\CenterShareType;
use Modules\Inventory\Models\Service;

class MedicalServiceService
{
    public function list(array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        return Service::query()
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$v}%")
                ->orWhere('code', 'like', "%{$v}%")))
            ->when($filters['dept'] ?? null, fn ($q, $v) => $q->where('dept', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderBy('dept')
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function create(array $data): Service
    {
        return Service::create($this->calculateShares($data));
    }

    public function update(string $id, array $data): Service
    {
        $service = Service::findOrFail($id);

        // A service always keeps a code: a blank one leaves the current code untouched.
        if (blank($data['code'] ?? null)) {
            unset($data['code']);
        } else {
            $data['code'] = mb_strtoupper(trim($data['code']));
        }

        $original = $service->getAttributes();

        $service->update($this->calculateShares($data));

        $changed = array_keys($service->getChanges());

        // The bookings' dues, fund entries and revenue lines were posted from
        // the old settings — re-align them with the edit.
        if ($changed !== []) {
            app(ResyncServiceAccountingAction::class)->execute($service->id, $original, $changed);
        }

        return $service;
    }

    public function delete(string $id): void
    {
        Service::findOrFail($id)->delete();
    }

    public function toggleStatus(string $id, string $status): void
    {
        Service::where('id', $id)->update(['status' => $status]);
    }

    /**
     * Splits the configured price into the hospital's center cut only — the
     * doctor's fee is never derived from the service price/center split.
     * It comes exclusively from the Doctors module (per-doctor per-service
     * fee, falling back to the service's default_dr_fee).
     */
    private function calculateShares(array $data): array
    {
        $price = (float) ($data['price'] ?? 0);
        $val = (float) ($data['center_val'] ?? 0);
        $type = $data['center_type'] instanceof CenterShareType ? $data['center_type'] : CenterShareType::from($data['center_type'] ?? 'pct');

        $centerShare = ($type === CenterShareType::Percentage)
            ? round($price * $val / 100, 2)
            : $val;

        $data['center_share'] = $centerShare;
        $data['center_type'] = $type;

        return $data;
    }
}
