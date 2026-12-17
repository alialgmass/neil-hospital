<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\TreasuryEntry;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TreasurySourceLabelTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
        Permission::firstOrCreate(['name' => 'treasury.view', 'guard_name' => 'web']);
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('treasury.view');
    }

    private function makeEntry(string $source): TreasuryEntry
    {
        return TreasuryEntry::create([
            'type' => 'in',
            'description' => 'حركة',
            'amount' => 100,
            'date' => today()->toDateString(),
            'source' => $source,
            'created_by' => $this->user->id,
        ]);
    }

    public function test_known_source_gets_its_arabic_label(): void
    {
        $entry = $this->makeEntry(JournalSource::AUTO_BOOKING->value);

        $this->assertSame('حجز تلقائي', $entry->source_label);
    }

    public function test_unknown_source_falls_back_to_the_raw_value(): void
    {
        $this->assertSame('legacy_thing', $this->makeEntry('legacy_thing')->source_label);
    }

    public function test_treasury_page_sends_the_label_with_each_entry(): void
    {
        $this->makeEntry(JournalSource::DOCTOR_PAYMENT->value);

        $this->actingAs($this->user)
            ->get(route('treasury.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('entries.data.0.source_label', 'صرف مستحقات طبيب'));
    }
}
