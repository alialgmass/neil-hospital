<?php

namespace Tests\Feature\MedicalRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tickets 11, 12, 14, 17, 19 — each party signs only its own section of the
 * two-party / departmental forms. A role never opens every form of its
 * department: the section's permission AND responsibility must both match.
 */
class FormResponsibilityMatrixTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function sections(): array
    {
        return [
            'FM-09 physician part' => ['NIC-MR-FM-09', 'physician', 'doctor', 'nurse'],
            'FM-09 nursing part' => ['NIC-MR-FM-09', 'nursing', 'nurse', 'doctor'],
            'FM-10 ward items' => ['NIC-MR-FM-10', 'ward_nurse', 'nurse', 'or_nurse'],
            'FM-10 OR items' => ['NIC-MR-FM-10', 'or_nurse', 'or_nurse', 'nurse'],
            'FM-11 handing over' => ['NIC-MR-FM-11', 'handing_over', 'nurse', 'or_nurse'],
            'FM-11 receiving' => ['NIC-MR-FM-11', 'receiving', 'or_nurse', 'nurse'],
            'FM-12 handing over' => ['NIC-MR-FM-12', 'handing_over', 'pacu_nurse', 'nurse'],
            'FM-12 receiving' => ['NIC-MR-FM-12', 'receiving', 'nurse', 'pacu_nurse'],
            'FM-13 pre-anesthesia' => ['NIC-MR-FM-13', 'assessment', 'anesthesiologist', 'doctor'],
            'FM-14 anesthesia record' => ['NIC-MR-FM-14', 'record', 'anesthesiologist', 'nurse'],
            'FM-15 PACU nursing' => ['NIC-MR-FM-15', 'pacu_nursing', 'pacu_nurse', 'nurse'],
            'FM-17 count' => ['NIC-MR-FM-17', 'count', 'or_nurse', 'nurse'],
            'FM-17 surgeon ack' => ['NIC-MR-FM-17', 'doctor_ack', 'doctor', 'or_nurse'],
            'FM-21 intra-op notes' => ['NIC-MR-FM-21', 'notes', 'or_nurse', 'pacu_nurse'],
            'FM-22 readiness' => ['NIC-MR-FM-22', 'readiness', 'or_nurse', 'nurse'],
            'FM-22 anesthesia ack' => ['NIC-MR-FM-22', 'anesthesia_ack', 'anesthesiologist', 'or_nurse'],
            'FM-23 rights' => ['NIC-MR-FM-23', 'acknowledgement', 'admission_office', 'or_nurse'],
            'FM-24 surgeon declaration' => ['NIC-MR-FM-24', 'physician_declaration', 'doctor', 'admission_office'],
            'FM-25 anesthesia declaration' => ['NIC-MR-FM-25', 'physician_declaration', 'anesthesiologist', 'doctor'],
            'FM-26 SSI (manager only)' => ['NIC-MR-FM-26', 'surveillance', 'admin', 'nurse'],
        ];
    }

    private function user(string $role): User
    {
        return $role === 'doctor' ? $this->doctorUser() : $this->userWithRole($role);
    }

    #[DataProvider('sections')]
    public function test_only_the_owning_party_can_sign(string $formCode, string $sectionKey, string $allowedRole, string $deniedRole): void
    {
        $episode = $this->openEpisode();
        $instanceId = $this->startForm($episode, $formCode, $this->userWithRole('admin'));
        $url = "/medical-record/forms/{$instanceId}/sections/{$sectionKey}/sign";

        $this->actingAs($this->user($deniedRole))
            ->post($url, ['data' => [], 'idempotency_key' => 'denied'])
            ->assertForbidden();

        $response = $this->actingAs($this->user($allowedRole))
            ->post($url, ['data' => [], 'idempotency_key' => 'allowed'])
            ->assertRedirect();

        // Required clinical fields may still block the empty payload — that is a 422, never a 403.
        $this->assertNotSame(403, $response->status());
    }

    public function test_the_ssi_form_cannot_be_started_by_clinical_staff_until_a_department_is_assigned(): void
    {
        $episode = $this->openEpisode();

        foreach (['nurse', 'or_nurse', 'doctor'] as $role) {
            $this->actingAs($this->user($role))
                ->post("/medical-record/episodes/{$episode->id}/forms/NIC-MR-FM-26")
                ->assertForbidden();
        }
    }

    public function test_reference_and_index_pages_cannot_be_started(): void
    {
        $episode = $this->openEpisode();

        foreach (['NIC-INDEX.01', 'NIC-INDEX.03', 'NIC-MR-FM-27'] as $code) {
            $this->actingAs($this->userWithRole('admin'))
                ->post("/medical-record/episodes/{$episode->id}/forms/{$code}")
                ->assertForbidden();
        }
    }

    public function test_an_unknown_form_code_is_not_found(): void
    {
        $episode = $this->openEpisode();

        $this->actingAs($this->userWithRole('admin'))
            ->post("/medical-record/episodes/{$episode->id}/forms/NIC-MR-FM-99")
            ->assertNotFound();
    }
}
