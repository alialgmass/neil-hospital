<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Modules\Accounting\Services\GuideConformanceService;
use Modules\Booking\Models\Booking;
use Modules\Inventory\Models\InventoryItem;

class AlertService
{
    /**
     * Get all active system alerts.
     */
    public function getAlerts(): array
    {
        return [
            'inventory' => $this->getLowStockAlerts(),
            'finance' => [...$this->getLedgerIntegrityAlerts(), ...$this->getUnpaidBookingAlerts()],
        ];
    }

    /**
     * Get count of all active alerts.
     */
    public function getAlertCount(): int
    {
        $alerts = $this->getAlerts();

        return count($alerts['inventory']) + count($alerts['finance']);
    }

    /**
     * Findings items below minimum stock.
     */
    private function getLowStockAlerts(): array
    {
        return InventoryItem::active()->whereRaw('quantity <= min_quantity')
            ->where('min_quantity', '>', 0)
            ->get()
            ->map(fn ($item) => [
                'type' => 'low_stock',
                'title' => 'نقص في المخزون',
                'message' => "الصنف ({$item->name}) وصل للحد الأدنى ({$item->quantity} ".($item->unit?->label() ?? '').')',
                'item_id' => $item->id,
                'level' => 'warning',
            ])
            ->toArray();
    }

    /**
     * The daily ledger integrity check's failures (accounting:verify-guide).
     */
    private function getLedgerIntegrityAlerts(): array
    {
        $lastRun = Cache::get(GuideConformanceService::FAILURES_CACHE_KEY);

        return collect($lastRun['failed'] ?? [])
            ->map(fn (string $label) => [
                'type' => 'ledger_integrity',
                'title' => 'فحص سلامة الحسابات',
                'message' => "فشل الفحص: {$label} (آخر فحص {$lastRun['checked_at']}) — شغّل accounting:verify-guide للتفاصيل",
                'level' => 'danger',
            ])
            ->values()
            ->all();
    }

    /**
     * Find bookings that are unpaid and older than 24 hours.
     */
    private function getUnpaidBookingAlerts(): array
    {
        return Booking::where('pay_status', 'unpaid')
            ->where('visit_date', '<', now()->subDay())
            ->get()
            ->map(fn ($booking) => [
                'type' => 'unpaid_booking',
                'title' => 'حجز غير محصل',
                'message' => "الحجز ({$booking->file_no}) للمريض {$booking->patient_name} لم يتم تحصيله منذ يوم",
                'booking_id' => $booking->id,
                'level' => 'danger',
            ])
            ->toArray();
    }
}
