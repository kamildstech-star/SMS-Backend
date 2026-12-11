<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\StudentIntake\PrivateDocuments;
use App\Models\Role;
use App\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PhaseThreeIoAuditTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173')->withHeader('Accept', 'application/json');
        $this->school = AccessCatalog::initialize();
        $admin = $this->school->users()->create([
            'name' => 'Fictional admission auditor', 'email' => 'io-auditor@example.test',
            'is_active' => true, 'password' => 'Fictional fixture password 123!',
        ]);
        $admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
        $this->postJson('/login', ['email' => $admin->email, 'password' => 'Fictional fixture password 123!'])->assertNoContent();
    }

    public function test_csv_preview_detects_unicode_whitespace_duplicates_before_issuing_a_token(): void
    {
        $target = implode(',', $this->academicTarget());
        $csv = "name,date_of_birth,year_id,year_class_id,section_id,starts_on\n"
            ."Fixture Student,2015-03-03,{$target}\n"
            ."\u{00A0}fixture\u{2003}student\u{00A0},2015-03-03,{$target}\n";

        $result = $this->post('/api/v1/students/import', [
            'mode' => 'preview', 'file' => UploadedFile::fake()->createWithContent('audit.csv', $csv),
        ])->assertOk()->assertJsonPath('data.total_rows', 2)->assertJsonPath('data.valid_rows', 0)
            ->assertJsonPath('data.invalid_rows', 2)->assertJsonMissingPath('data.preview_token');
        $this->assertSame([2, 3], array_column($result->json('data.errors'), 'row'));
        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_admission_file_availability_uses_exact_owner_and_verified_size(): void
    {
        Storage::fake('local');
        $target = $this->academicTarget();
        $one = $this->application($target, 'APP-F01');
        $two = $this->application($target, 'APP-F02');
        $path = "/api/v1/admissions/{$one}/documents";
        $bytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
        $id = $this->post($path, ['kind' => 'consent', 'file' => UploadedFile::fake()->createWithContent('Fixture.pdf', $bytes)])
            ->assertCreated()->json('data.id');
        $this->post("/api/v1/admissions/{$two}/documents", [
            'kind' => 'identity', 'file' => UploadedFile::fake()->createWithContent('OtherFixture.pdf', $bytes),
        ])->assertCreated();
        $service = app(PrivateDocuments::class);
        $this->assertSame(['consent'], $service->availableKinds($this->school->id, $one));
        $this->assertSame([], $service->availableKinds($this->school->id, $one, ['identity']));
        $this->assertSame([], $service->availableKinds($this->school->id, $one, []));
        $this->assertSame(['identity'], $service->availableKinds($this->school->id, $two));
        $foreign = School::query()->create(['code' => 'io-foreign', 'name' => 'Fictional other school']);
        $this->assertSame([], $service->availableKinds($foreign->id, $one));

        $url = "{$path}/{$id}/download";
        $download = $this->get($url)->assertOk()->assertDownload('Fixture.pdf');
        $this->assertSame($bytes, $download->streamedContent());
        $storageKey = DB::table('attachments')->where(['subject_type' => 'admission_applications', 'subject_id' => $one])->value('storage_key');
        Storage::disk('local')->put($storageKey, substr($bytes, 0, -1));
        $this->assertSame([], $service->availableKinds($this->school->id, $one));
        $this->get($url)->assertNotFound();
        Storage::disk('local')->delete($storageKey);
        $this->assertSame([], $service->availableKinds($this->school->id, $one));
        $this->get($url)->assertNotFound();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'documents.downloaded')->count());
    }

    private function academicTarget(): array
    {
        $now = now();
        $year = DB::table('academic_years')->insertGetId([
            'school_id' => $this->school->id, 'code' => 'fixture-year', 'name' => 'Fixture Year',
            'status' => 'open', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $class = DB::table('classes')->insertGetId([
            'school_id' => $this->school->id, 'code' => 'G4', 'name' => 'Fixture grade',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $offering = DB::table('year_classes')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $year, 'class_id' => $class,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $section = DB::table('sections')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $year, 'year_class_id' => $offering,
            'code' => 'A', 'name' => 'Fixture section',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section, 'starts_on' => '2027-08-15'];
    }

    private function application(array $target, string $reference): int
    {
        return DB::table('admission_applications')->insertGetId($target + [
            'school_id' => $this->school->id, 'reference' => $reference,
            'name' => 'Fictional Applicant', 'date_of_birth' => '2015-06-10', 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
