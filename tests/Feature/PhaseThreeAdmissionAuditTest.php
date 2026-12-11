<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PhaseThreeAdmissionAuditTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/admissions';

    private array $placement;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
            'sms.admission_required_documents' => '',
        ]);
        Storage::fake('local');
        $school = AccessCatalog::initialize();
        $admin = $school->users()->create([
            'name' => 'Synthetic Registrar', 'email' => 'registrar@example.test',
            'password' => 'Fixture admissions only 080!', 'is_active' => true,
        ])->refresh();
        $admin->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $this->actingAs($admin->refresh(), 'web')
            ->withSession([Sessions::EPOCH_KEY => $admin->session_epoch])->withHeader('Origin', 'http://127.0.0.1:5173');
        $catalog = app(AcademicCatalog::class);
        $class = $catalog->save($admin, AcademicResource::Classes, null, ['code' => 'CA', 'name' => 'Checklist Class']);
        $year = $catalog->save($admin, AcademicResource::Years, null, [
            'code' => 'CHK', 'name' => 'Checklist Year', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01',
        ]);
        $offering = $catalog->save($admin, AcademicResource::YearClasses, null, ['year_id' => $year['id'], 'class_id' => $class['id']]);
        $section = $catalog->save($admin, AcademicResource::Sections, null, [
            'year_id' => $year['id'], 'year_class_id' => $offering['id'], 'code' => 'A', 'name' => 'Checklist Section',
        ]);
        $this->placement = ['year_id' => $year['id'], 'year_class_id' => $offering['id'],
            'section_id' => $section['id'], 'starts_on' => '2028-08-01'];
    }

    public function test_checklist_is_scoped_and_snapshotted_and_missing_private_files_block_approval(): void
    {
        config(['sms.admission_required_documents' => 'consent, prior_school,consent']);
        $path = $this->draft('Checklist applicant');
        $other = $this->draft('Other applicant');
        $this->upload($other, 'consent');
        $this->upload($path, 'prior_school');
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.required_document_kinds', ['consent', 'prior_school'])
            ->assertJsonPath('data.missing_document_kinds', ['consent']);
        $this->postJson($path.'/submit')->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.version', 1);

        $this->upload($path, 'consent');
        $this->postJson($path.'/submit')->assertOk()->assertJsonPath('data.missing_document_kinds', []);
        $this->postJson($path.'/review')->assertOk();
        config(['sms.admission_required_documents' => 'address']);
        $key = DB::table('attachments')->where('subject_id', (int) basename($path))
            ->where('original_name', 'consent.pdf')->value('storage_key');
        $this->assertIsString($key);
        Storage::disk('local')->delete($key);
        $this->getJson($path)->assertOk()->assertJsonPath('data.required_document_kinds', ['consent', 'prior_school'])
            ->assertJsonPath('data.missing_document_kinds', ['consent']);
        $this->postJson($path.'/approve')->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('enrollments', 0);

        $this->upload($path, 'consent');
        $student = $this->postJson($path.'/approve')->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.required_document_kinds', ['consent', 'prior_school'])
            ->json('data.student_id');
        $this->postJson($path.'/approve')->assertOk()->assertJsonPath('data.student_id', $student);
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_placements', 1);
    }

    public function test_duplicate_pending_submissions_do_not_create_a_second_pending_application(): void
    {
        $one = $this->draft('Example Applicant');
        $two = $this->draft('example  applicant');
        $this->postJson($one.'/submit')->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->postJson($one.'/submit')->assertOk();
        $this->postJson($two.'/submit')->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->getJson($two)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->postJson($one.'/review')->assertOk();
        $this->postJson($two.'/submit')->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($one.'/reject', ['reason' => 'Synthetic review complete.'])->assertOk();
        $this->postJson($two.'/submit')->assertOk();
        $this->assertDatabaseCount('students', 0);
    }

    public function test_unknown_configuration_does_not_silently_waive_document_requirements(): void
    {
        $path = $this->draft('Fixture with invalid policy');
        config(['sms.admission_required_documents' => 'consnt']);
        $this->postJson($path.'/submit')->assertServiceUnavailable();
        $this->assertDatabaseHas('admission_applications', ['id' => (int) basename($path), 'status' => 'draft', 'version' => 1]);
    }

    private function draft(string $name): string
    {
        return self::ROOT.'/'.$this->postJson(self::ROOT, $this->placement + [
            'name' => $name, 'date_of_birth' => '2015-02-01',
        ])->assertCreated()->json('data.id');
    }

    private function upload(string $path, string $kind): void
    {
        $this->post($path.'/documents', [
            'kind' => $kind, 'file' => UploadedFile::fake()->createWithContent($kind.'.pdf', "%PDF-1.4\n% Fictional only\n%%EOF\n"),
        ], ['Accept' => 'application/json'])->assertCreated();
    }
}
