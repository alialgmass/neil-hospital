<?php

namespace Tests\Feature\Accounting;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/**
 * The description columns hold 300 characters. MySQL refuses a longer one
 * (SQLite does not), which left a cancelled booking half reversed.
 */
class LongNarrationTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    public function test_a_narration_never_exceeds_the_column_with_its_ellipsis(): void
    {
        foreach (range(280, 320) as $length) {
            $text = str_repeat('ا', $length);

            $this->assertLessThanOrEqual(300, mb_strlen(JournalNarration::make($text)));
            $this->assertLessThanOrEqual(300, mb_strlen(JournalNarration::append($text, 'يخص 2026-11-30 (شهر مقفل)')));
        }

        $this->assertSame(str_repeat('ا', 300), JournalNarration::make(str_repeat('ا', 300)));
        $this->assertSame(str_repeat('ا', 299).'…', JournalNarration::make(str_repeat('ا', 301)));
    }

    public function test_cancelling_a_booking_with_a_long_service_name_reverses_everything(): void
    {
        $this->setUpBookingLedger();
        $service = $this->service(Department::Surgery, 1000, [
            'name' => 'ازاله الجسم الزجاجي وحقن زيت سيلكون وازاله عدسه وتركيب عدسه ثانويه', 'dev_treasury_fee' => 50,
        ]);
        $booking = $this->book($service);
        $this->pay($booking, 1000);

        $this->moveTo($booking, 'cancelled');

        $this->assertSame(0, JournalEntry::where('reference', $booking->file_no)->whereNull('reversed_at')->whereNull('reversal_of_id')->count());
        $this->assertEquals(0.0, $this->balance('1010'));

        foreach ([JournalEntry::class, TreasuryEntry::class] as $model) {
            $longest = $model::pluck('description')->max(fn (string $description): int => mb_strlen($description));
            $this->assertLessThanOrEqual(300, $longest, $model);
        }
    }

    public function test_a_long_hand_built_description_is_shortened_when_posted(): void
    {
        $this->setUpBookingLedger();

        $entry = app(JournalService::class)->record([
            'date' => '2026-12-27',
            'description' => str_repeat('بند ', 120),
            'debit_account_id' => Account::where('code', '1020')->value('id'),
            'credit_account_id' => Account::where('code', '1010')->value('id'),
            'amount' => 10,
            'source' => JournalSource::MANUAL,
        ]);

        $this->assertLessThanOrEqual(300, mb_strlen($entry->fresh()->description));
    }
}
