<?php

namespace Modules\Surgery\Console\Commands;

use App\Enums\Department;
use Illuminate\Console\Command;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\ConfirmedState;
use Modules\Booking\States\InProgressState;
use Modules\Booking\States\WaitingState;
use Modules\Surgery\DTOs\SurgeryData;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Services\SurgeryService;

/**
 * Repairs bookings saved before their case followed them: open bookings that
 * never got a case, and cases left without the service name by a booking edit.
 */
class SyncBookingCasesCommand extends Command
{
    protected $signature = 'surgery:sync-booking-cases {--apply : Write the changes; without it they are only listed}';

    protected $description = 'Create or repair the surgery / lasik / laser case of existing bookings';

    public function handle(SurgeryService $surgeryService): int
    {
        $apply = (bool) $this->option('apply');
        $operationDepts = array_filter(Department::cases(), fn (Department $dept): bool => $dept->isOperation());

        $missing = Booking::query()
            ->whereIn('dept', $operationDepts)
            ->whereIn('status', [WaitingState::$name, ConfirmedState::$name, InProgressState::$name])
            ->whereDoesntHave('surgery')
            ->get();

        $unnamed = Surgery::query()
            ->with('booking')
            ->where(fn ($query) => $query->whereNull('procedure')->orWhere('procedure', ''))
            ->whereHas('booking', fn ($query) => $query->whereIn('dept', $operationDepts)->whereNotNull('service_name')->where('service_name', '!=', ''))
            ->get();

        foreach ($missing as $booking) {
            $this->line("حالة ناقصة: {$booking->file_no} — {$booking->dept->label()} — ".($booking->service_name ?: 'بدون خدمة'));

            if ($apply) {
                $surgeryService->schedule(SurgeryData::fromBooking($booking));
            }
        }

        foreach ($unnamed as $surgery) {
            $this->line("بدون اسم خدمة: {$surgery->booking->file_no} — {$surgery->booking->service_name}");

            if ($apply) {
                $surgery->update(['procedure' => $surgery->booking->service_name]);
            }
        }

        $total = $missing->count() + $unnamed->count();
        $this->info($apply ? "تم إصلاح {$total}." : "المطلوب إصلاحه: {$total}. شغّل الأمر مع --apply للتنفيذ.");

        return self::SUCCESS;
    }
}
