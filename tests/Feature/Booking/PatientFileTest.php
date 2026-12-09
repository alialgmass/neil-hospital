<?php

namespace Tests\Feature\Booking;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\InsuranceCompany;
use Modules\Booking\Models\Service;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\States\DraftState;
use Modules\Surgery\Models\Surgery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PatientFileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $permission = Permission::firstOrCreate(['name' => 'booking.view', 'guard_name' => 'web']);
        $uploadPermission = Permission::firstOrCreate(['name' => 'archive.upload', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $role->givePermissionTo([$permission, $uploadPermission]);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
    }

    private function makeBooking(string $fileNo, array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'file_no' => $fileNo,
            'patient_name' => 'مريض تجريبي',
            'dept' => 'clinic',
            'visit_date' => now()->toDateString(),
            'price' => 100,
            'paid_amount' => 100,
            'pay_method' => 'cash',
            'pay_status' => 'paid',
            'status' => 'completed',
            'created_by' => $this->user->id,
        ], $overrides));
    }

    public function test_patient_file_includes_media_files_key(): void
    {
        $this->actingAs($this->user);
        $this->makeBooking('TST-100');

        $response = $this->get(route('booking.patient-file', 'TST-100'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('booking/PatientFile')
            ->has('bookings.0.media_files')
        );
    }

    public function test_patient_file_returns_uploaded_archive_files(): void
    {
        Storage::fake('public');

        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-101');

        $file = UploadedFile::fake()->image('scan.jpg');
        $booking->addMedia($file)->toMediaCollection('archive-files');

        $response = $this->get(route('booking.patient-file', 'TST-101'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('booking/PatientFile')
            ->where('bookings.0.media_files.0.name', 'scan.jpg')
        );
    }

    public function test_archive_upload_can_be_completed_in_chunks(): void
    {
        Storage::fake('local');
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-CHUNK');
        $file = UploadedFile::fake()->image('large-scan.jpg');

        $init = $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'large-scan.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => $file->getSize(),
            'chunk_size' => 1048576,
            'total_chunks' => 1,
        ])->assertOk();
        $uploadId = $init->json('upload_id');

        $this->post(route('archive.upload.chunk', [$booking, $uploadId]), [
            'index' => 0,
            'chunk' => $file,
        ])->assertOk();

        $this->postJson(route('archive.upload.complete', [$booking, $uploadId]))
            ->assertOk()
            ->assertJsonStructure(['media_id']);

        $this->assertCount(1, $booking->fresh()->getMedia('archive-files'));
        $this->assertDatabaseMissing('archive_upload_sessions', ['id' => $uploadId]);
    }

    public function test_archive_upload_over_media_library_default_assembles_from_many_chunks(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-BIG');

        $chunkSize = 2 * 1024 * 1024;
        $content = "%PDF-1.4\n".str_repeat('A', 11 * 1024 * 1024);
        $parts = str_split($content, $chunkSize);

        $uploadId = $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'big-report.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => strlen($content),
            'chunk_size' => $chunkSize,
            'total_chunks' => count($parts),
        ])->assertOk()->json('upload_id');

        foreach ($parts as $index => $part) {
            $this->post(route('archive.upload.chunk', [$booking, $uploadId]), [
                'index' => $index,
                'chunk' => UploadedFile::fake()->createWithContent('big-report.pdf', $part),
            ])->assertOk();
        }

        $this->postJson(route('archive.upload.complete', [$booking, $uploadId]))->assertOk();

        $media = $booking->fresh()->getMedia('archive-files');
        $this->assertCount(1, $media);
        $this->assertSame(strlen($content), $media->first()->size);
        $this->assertSame([], Storage::disk('local')->allFiles('archive-chunks'));
    }

    public function test_archive_upload_init_rejects_files_over_100_mb(): void
    {
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-HUGE');
        $size = 100 * 1024 * 1024 + 1;

        $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'huge.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => $size,
            'chunk_size' => 2 * 1024 * 1024,
            'total_chunks' => (int) ceil($size / (2 * 1024 * 1024)),
        ])->assertUnprocessable()->assertJsonValidationErrors('file_size');

        $this->assertDatabaseCount('archive_upload_sessions', 0);
    }

    public function test_archive_upload_init_rejects_unsupported_extension(): void
    {
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-EXE');

        $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'virus.exe',
            'mime_type' => 'application/octet-stream',
            'file_size' => 1024,
            'chunk_size' => 1048576,
            'total_chunks' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('file_name');
    }

    public function test_archive_upload_init_rejects_inconsistent_chunk_count(): void
    {
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-COUNT');

        $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'scan.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 3 * 1048576,
            'chunk_size' => 1048576,
            'total_chunks' => 1,
        ])->assertUnprocessable();
    }

    public function test_archive_upload_complete_fails_when_chunks_are_missing(): void
    {
        Storage::fake('local');
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-MISSING');

        $uploadId = $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'scan.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 2 * 1048576,
            'chunk_size' => 1048576,
            'total_chunks' => 2,
        ])->assertOk()->json('upload_id');

        $this->post(route('archive.upload.chunk', [$booking, $uploadId]), [
            'index' => 0,
            'chunk' => UploadedFile::fake()->create('scan.pdf', 1024),
        ])->assertOk();

        $this->postJson(route('archive.upload.complete', [$booking, $uploadId]))
            ->assertUnprocessable();

        $this->assertCount(0, $booking->fresh()->getMedia('archive-files'));
        $this->assertDatabaseHas('archive_upload_sessions', ['id' => $uploadId]);
    }

    public function test_archive_upload_complete_cleans_up_when_assembled_size_mismatches(): void
    {
        Storage::fake('local');
        $this->actingAs($this->user);
        $booking = $this->makeBooking('TST-SIZE');

        $uploadId = $this->postJson(route('archive.upload.init', $booking), [
            'file_name' => 'scan.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 5000,
            'chunk_size' => 1048576,
            'total_chunks' => 1,
        ])->assertOk()->json('upload_id');

        $this->post(route('archive.upload.chunk', [$booking, $uploadId]), [
            'index' => 0,
            'chunk' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\nshort"),
        ])->assertOk();

        $this->postJson(route('archive.upload.complete', [$booking, $uploadId]))
            ->assertUnprocessable();

        $this->assertCount(0, $booking->fresh()->getMedia('archive-files'));
        $this->assertDatabaseMissing('archive_upload_sessions', ['id' => $uploadId]);
        $this->assertSame([], Storage::disk('local')->allFiles('archive-chunks'));
    }

    public function test_archive_store_flashes_the_new_booking_id_for_chunked_attachments(): void
    {
        $createPermission = Permission::firstOrCreate(['name' => 'archive.create', 'guard_name' => 'web']);
        $this->user->givePermissionTo($createPermission);
        $this->actingAs($this->user);

        $response = $this->post(route('archive.store'), [
            'patient_name' => 'مريض أرشيف',
            'dept' => 'clinic',
            'visit_date' => now()->toDateString(),
        ]);

        $bookingId = Booking::where('patient_name', 'مريض أرشيف')->value('id');
        $this->assertNotNull($bookingId);
        $response->assertRedirect(route('archive'))
            ->assertInertiaFlash('archivedBookingId', $bookingId);
    }

    public function test_patient_file_exposes_full_patient_identity_fields(): void
    {
        $this->actingAs($this->user);
        $this->makeBooking('TST-102', [
            'national_id' => '29001011234567',
            'gender' => 'male',
            'kinship_degree' => 'father',
        ]);

        $response = $this->get(route('booking.patient-file', 'TST-102'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('booking/PatientFile')
            ->where('patient.national_id', '29001011234567')
            ->where('patient.gender', 'male')
            ->where('patient.kinship_degree', 'father')
            ->where('patient.kinship_degree_label', 'الوالد')
        );
    }

    public function test_patient_file_eager_loads_service_surgery_and_insurance_claim(): void
    {
        $this->actingAs($this->user);

        $service = Service::create(['name' => 'مياه بيضاء', 'dept' => 'surgery', 'price' => 5000]);
        $company = InsuranceCompany::create(['name' => 'شركة التأمين', 'coverage_pct' => 80]);

        $booking = $this->makeBooking('TST-103', ['service_id' => $service->id, 'dept' => 'surgery']);

        Surgery::create([
            'booking_id' => $booking->id,
            'dept' => 'surgery',
            'procedure' => 'استئصال المياه البيضاء',
            'status' => 'completed',
        ]);

        InsuranceClaim::create([
            'booking_id' => $booking->id,
            'insurance_company_id' => $company->id,
            'service_id' => $service->id,
            'patient_name' => $booking->patient_name,
            'file_no' => $booking->file_no,
            'service_name' => $service->name,
            'invoice_amount' => 5000,
            'discount' => 0,
            'insurance_share' => 4000,
            'patient_share' => 1000,
            'status' => DraftState::class,
            'service_date' => $booking->visit_date,
            'claim_date' => today()->toDateString(),
            'created_by' => $this->user->id,
        ]);

        $response = $this->get(route('booking.patient-file', 'TST-103'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('booking/PatientFile')
            ->where('bookings.0.service.name', 'مياه بيضاء')
            ->where('bookings.0.surgery.procedure', 'استئصال المياه البيضاء')
            ->where('bookings.0.insurance_claim.company.name', 'شركة التأمين')
            ->where('bookings.0.insurance_claim.insurance_share', 4000)
        );
    }
}
