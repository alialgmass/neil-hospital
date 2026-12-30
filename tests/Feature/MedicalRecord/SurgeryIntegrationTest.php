<?php

namespace Tests\Feature\MedicalRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Doctor\Models\Doctor;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Modules\Surgery\Models\Surgery;
use Tests\TestCase;

/**
 * Tickets 13 and 15 — PACU Aldrete totals are computed by the server; the
 * operative report and post-op plan write through to the existing Surgery.
 */
class SurgeryIntegrationTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    private User $surgeon;

    private Surgery $surgery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutVite();

        $booking = $this->makeBooking();
        $this->surgeon = $this->doctorUser();
        $this->surgery = Surgery::create([
            'booking_id' => $booking->id,
            'surgeon_id' => Doctor::where('user_id', $this->surgeon->id)->value('id'),
            'dept' => 'surgery',
            'status' => 'in_progress',
            'procedure' => 'Phaco + IOL',
            'post_op_notes' => 'ملاحظات سابقة',
            'started_at' => '2026-12-15 09:00:00',
        ]);
        $this->episode = $this->openEpisode($booking);
    }

    private function aldrete(string $suffix, array $scores): array
    {
        return array_combine(array_map(fn ($k) => "{$k}_{$suffix}", ['motor', 'abp', 'consciousness', 'spo2', 'respiratory']), $scores);
    }

    public function test_aldrete_totals_are_computed_by_the_server(): void
    {
        $pacu = $this->userWithRole('pacu_nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-15', $pacu);

        $this->actingAs($pacu)->post("/medical-record/forms/{$instanceId}/sections/pacu_nursing/sign", [
            'data' => [...$this->aldrete('arrival', ['2', '1', '1', '2', '2']), 'aldrete_arrival_total' => 10],
            'idempotency_key' => 'p1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $data = FormSection::query()->where('section_key', 'pacu_nursing')->sole()->data;
        $this->assertSame(8, $data['aldrete_arrival_total']);
        $this->assertFalse($data['aldrete_arrival_suitable']);

        $anesthesia = $this->doctorUser(isAnesthesiologist: true, role: 'anesthesiologist');
        $this->actingAs($anesthesia)->post("/medical-record/forms/{$instanceId}/sections/pacu_discharge/sign", [
            'data' => [...$this->aldrete('discharge', ['2', '2', '2', '2', '2']), 'ready_for_discharge' => 'yes'],
            'idempotency_key' => 'p2',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $data = FormSection::query()->where('section_key', 'pacu_discharge')->sole()->data;
        $this->assertSame(10, $data['aldrete_discharge_total']);
        $this->assertTrue($data['aldrete_discharge_suitable']);
    }

    public function test_signing_the_operative_report_updates_the_existing_surgery_without_copying(): void
    {
        Carbon::setTestNow('2026-12-15 11:00:00');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-18', $this->surgeon);

        $this->actingAs($this->surgeon)->post("/medical-record/forms/{$instanceId}/sections/report/sign", [
            'data' => [
                'operation_category' => 'elective',
                'pre_op_diagnosis' => 'Senile cataract OD',
                'op_report' => 'Uneventful phaco, IOL in the bag',
                'has_complications' => 'no',
                'complications' => 'None',
                'post_op_diagnosis' => 'Pseudophakia OD',
                'has_implant' => 'yes',
                'implant_device' => 'Acrysof IQ',
            ],
            'idempotency_key' => 'r1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, Surgery::count());
        $surgery = $this->surgery->fresh();
        $this->assertSame('Uneventful phaco, IOL in the bag', $surgery->op_report);
        $this->assertSame('None', $surgery->complications);
        $this->assertSame('ملاحظات سابقة', $surgery->post_op_notes);

        $data = FormSection::sole()->data;
        $this->assertArrayNotHasKey('op_report', $data);
        $this->assertArrayNotHasKey('complications', $data);
        $this->assertSame('Acrysof IQ', $data['implant_device']);

        $this->assertSame('Uneventful phaco, IOL in the bag', Signature::sole()->data_snapshot['op_report']);

        $this->actingAs($this->surgeon)->get("/medical-record/forms/{$instanceId}")
            ->assertInertia(fn ($page) => $page->where('sections.0.data.op_report', 'Uneventful phaco, IOL in the bag'));
    }

    public function test_amending_the_operative_report_updates_the_surgery_and_keeps_the_original_snapshot(): void
    {
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-18', $this->surgeon);
        $base = ['operation_category' => 'elective', 'pre_op_diagnosis' => 'x', 'op_report' => 'v1', 'has_complications' => 'no', 'post_op_diagnosis' => 'y', 'has_implant' => 'no'];
        $this->actingAs($this->surgeon)->post("/medical-record/forms/{$instanceId}/sections/report/sign", ['data' => $base, 'idempotency_key' => 'r1']);
        $endedAt = $this->surgery->fresh()->ended_at;

        Carbon::setTestNow(now()->addHour());
        $this->actingAs($this->surgeon)->post("/medical-record/forms/{$instanceId}/sections/report/amend", ['data' => [...$base, 'op_report' => 'v2'], 'reason' => 'إضافة', 'idempotency_key' => 'r2'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('v2', $this->surgery->fresh()->op_report);
        $this->assertEquals($endedAt, $this->surgery->fresh()->ended_at);
        $this->assertSame('v1', Signature::query()->where('action', 'sign')->sole()->data_snapshot['op_report']);
    }

    public function test_the_operative_report_needs_an_existing_surgery_record(): void
    {
        $booking = $this->makeBooking('surgery', 'P-777-001');
        $episode = $this->openEpisode($booking);
        $instanceId = $this->startForm($episode, 'NIC-MR-FM-18', $this->surgeon);

        $this->actingAs($this->surgeon)->post("/medical-record/forms/{$instanceId}/sections/report/sign", [
            'data' => ['operation_category' => 'elective', 'pre_op_diagnosis' => 'x', 'op_report' => 'r', 'has_complications' => 'no', 'post_op_diagnosis' => 'y', 'has_implant' => 'no'],
            'idempotency_key' => 'r3',
        ])->assertSessionHasErrors('section');

        $this->assertSame(0, Signature::count());
    }

    public function test_post_op_special_remarks_are_written_to_the_surgery_post_op_notes(): void
    {
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-19', $this->surgeon);

        $this->actingAs($this->surgeon)->post("/medical-record/forms/{$instanceId}/sections/plan/sign", [
            'data' => ['transfer_to' => 'ward', 'special_remarks' => 'متابعة ضغط العين بعد 6 ساعات'],
            'idempotency_key' => 'pl',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('متابعة ضغط العين بعد 6 ساعات', $this->surgery->fresh()->post_op_notes);
        $this->assertArrayNotHasKey('special_remarks', FormSection::sole()->data);
    }

    public function test_a_report_on_a_surgery_not_in_progress_never_completes_it(): void
    {
        $this->surgery->update(['status' => 'scheduled']);
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-18', $this->surgeon);

        $this->actingAs($this->surgeon)->post("/medical-record/forms/{$instanceId}/sections/report/sign", [
            'data' => ['operation_category' => 'elective', 'pre_op_diagnosis' => 'x', 'op_report' => 'r', 'has_complications' => 'no', 'post_op_diagnosis' => 'y', 'has_implant' => 'no'],
            'idempotency_key' => 'r4',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $surgery = $this->surgery->fresh();
        $this->assertSame('r', $surgery->op_report);
        $this->assertSame('scheduled', (string) $surgery->status);
        $this->assertNull($surgery->ended_at);
    }
}
