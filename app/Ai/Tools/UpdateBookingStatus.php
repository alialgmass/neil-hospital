<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Actions\UpdateBookingStatusAction;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\BookingStatus;
use Stringable;
use Throwable;

class UpdateBookingStatus implements Approvable, RequiresPermission, Tool
{
    use AuthorizesTool, InteractsWithApprovals;

    public function __construct()
    {
        $this->requireApproval('تغيير حالة حجز يتطلب موافقة المستخدم.');
    }

    public function permissions(): array
    {
        return ['booking.edit'];
    }

    public function description(): Stringable|string
    {
        return 'Change the status of a booking identified by its ID or file number. Requires user approval before it runs.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $statuses = BookingStatus::visibleStatusNames();

        $data = $request->validate([
            'booking_id' => ['nullable', 'string'],
            'file_no' => ['nullable', 'string'],
            'status' => ['required', 'string', 'in:'.implode(',', $statuses)],
            'cancel_reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (blank($data['booking_id'] ?? null) && blank($data['file_no'] ?? null)) {
            return json_encode(['error' => 'يجب تحديد الحجز عبر booking_id أو file_no.'], JSON_UNESCAPED_UNICODE);
        }

        $booking = filled($data['booking_id'] ?? null)
            ? Booking::find($data['booking_id'])
            : Booking::query()->where('file_no', $data['file_no'])->latest('created_at')->first();

        if (! $booking) {
            return json_encode(['error' => 'لم يتم العثور على الحجز.'], JSON_UNESCAPED_UNICODE);
        }

        try {
            $updated = app(UpdateBookingStatusAction::class)->execute(
                $booking->id,
                $data['status'],
                $data['cancel_reason'] ?? null,
            );
        } catch (Throwable $e) {
            return $this->failed($e);
        }

        $label = collect(BookingStatus::options())
            ->firstWhere('value', (string) $updated->status)['label'] ?? (string) $updated->status;

        return json_encode([
            'id' => $updated->id,
            'file_no' => $updated->file_no,
            'patient_name' => $updated->patient_name,
            'status' => (string) $updated->status,
            'status_label' => $label,
        ], JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'booking_id' => $schema->string()->nullable()->description('Booking ULID, if known.'),
            'file_no' => $schema->string()->nullable()->description('Booking file number, if the ULID is unknown.'),
            'status' => $schema->string()->required()->enum(BookingStatus::visibleStatusNames()),
            'cancel_reason' => $schema->string()->nullable()->description('Reason, required when cancelling.'),
        ];
    }
}
