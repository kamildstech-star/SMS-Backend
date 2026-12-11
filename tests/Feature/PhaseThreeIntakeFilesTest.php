<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PhaseThreeIntakeFilesTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1';

    private const HEADER = 'name,date_of_birth,year_id,year_class_id,section_id,starts_on,email,contact_phone,address';

    private School $school;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->user($this->school, 'Synthetic Admin', 'phase3-admin@example.test');
        $this->admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
    }

    public function test_import_requires_exact_approved_preview_and_replays_without_creating_rows_twice(): void
    {
        $this->csv(self::HEADER."\n")->assertUnauthorized();
        $this->acting($this->admin);
        $year = $this->academicTarget();
        $csv = "\xEF\xBB\xBF".self::HEADER."\r\n".
            $this->line('Synthetic, One', $year, '2015-04-15', 'fictional1@example.test', "Example street\nTest locality")."\r\n".
            $this->line('Synthetic Two', $year, '2015-04-16', 'fictional2@example.test')."\r\n";
        $preview = $this->csv($csv)->assertOk()->assertJsonPath('data.valid_rows', 2)->assertJsonPath('data.invalid_rows', 0);
        $this->assertStringNotContainsString('fictional1@example.test', (string) $preview->getContent());
        $token = $preview->json('data.preview_token');
        $this->assertIsString($token);
        $key = (string) Str::uuid();
        $this->assertDatabaseCount('students', 0);
        $this->csv($csv, 'commit', key: $key)->assertUnprocessable()->assertJsonValidationErrors('preview_token');

        $different = $csv."\r\n";
        $this->csv($different, 'commit', $token, $key)->assertUnprocessable()->assertJsonValidationErrors('preview_token');
        $other = $this->withGrants($this->school, 'Import delegate', ['students.view', 'students.import']);
        $this->acting($other);
        $this->csv($csv, 'commit', $token, $key)->assertUnprocessable()->assertJsonValidationErrors('preview_token');

        $this->acting($this->admin);
        $batch = $this->csv($csv, 'commit', $token, $key)->assertCreated()
            ->assertJsonPath('data.created_rows', 2)->assertJsonPath('data.replayed', false)->json('data.batch_id');
        $this->assertDatabaseCount('students', 2);
        $this->assertDatabaseCount('enrollments', 2);
        $this->assertDatabaseCount('enrollment_placements', 2);
        $this->assertDatabaseCount('student_import_rows', 2);
        $this->assertDatabaseHas('students', ['name' => 'Synthetic, One', 'address' => "Example street\nTest locality"]);
        $this->assertDatabaseHas('student_import_rows', ['batch_id' => $batch, 'source_row' => 4]);

        $this->travel(11)->minutes();
        $this->csv($csv, 'commit', $token, $key)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.batch_id', $batch);
        $this->csv($different, 'commit', $token, $key)->assertConflict();
        $this->csv($csv, 'commit', $token, (string) Str::uuid())->assertUnprocessable()->assertJsonValidationErrors('preview_token');
        $this->assertDatabaseCount('students', 2);
        $this->assertDatabaseCount('student_import_batches', 1);
        $audit = DB::table('audit_logs')->where('action', 'students.imported')->first();
        $this->assertNotNull($audit);
        $this->assertSame(['row_count' => 2], json_decode($audit->context, true));
    }

    public function test_invalid_rows_are_numbered_and_never_written(): void
    {
        $limited = $this->withGrants($this->school, 'Student viewer', ['students.view']);
        $this->acting($limited);
        $this->csv(self::HEADER."\n")->assertForbidden();
        $this->acting($this->admin);
        $year = $this->academicTarget();
        $wrong = array_replace($year, ['section_id' => 99999]);
        $csv = self::HEADER."\n".$this->line('Repeat Name', $year, '2015-06-01')."\n".
            $this->line(' repeat name ', $year, '2015-06-01')."\n".
            $this->line('Unrelated Name', $wrong, '2015-06-02')."\n".
            'Fewer cells,2015-06-03'."\n".
            'No placement,2015-06-04,,,,,,'."\n".
            $this->line('Good Name', $year, '2015-06-07')."\n";
        $result = $this->csv($csv)->assertOk()->assertJsonPath('data.total_rows', 6)
            ->assertJsonPath('data.invalid_rows', 5)->assertJsonPath('data.valid_rows', 1)
            ->assertJsonMissingPath('data.preview_token');
        $this->assertSame([2, 3, 4, 5, 6], array_column($result->json('data.errors'), 'row'));
        $this->assertStringNotContainsString('Unrelated Name', (string) $result->getContent());
        $this->csv(self::HEADER."\n\"not closed")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->csv(self::HEADER."\n\xFF")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('student_import_batches', 0);
    }

    public function test_preview_and_commit_prevent_importing_more_than_section_capacity(): void
    {
        $this->acting($this->admin);
        $year = $this->academicTarget(capacity: 2);
        $csv = self::HEADER."\n".$this->line('First seat', $year, '2015-07-01')."\n".
            $this->line('Second seat', $year, '2015-07-02')."\n";
        $token = $this->csv($csv)->assertOk()->assertJsonPath('data.valid_rows', 2)->json('data.preview_token');
        DB::table('sections')->where('id', $year['section_id'])->update(['capacity' => 1]);
        $this->csv($csv)->assertOk()->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.errors.0.row', 3)->assertJsonMissingPath('data.preview_token');
        $this->csv($csv, 'commit', $token, (string) Str::uuid())->assertUnprocessable()
            ->assertJsonPath('data.errors.0.row', 3)
            ->assertJsonValidationErrors('rows.3.section_id');
        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('enrollment_placements', 0);
        $this->assertDatabaseCount('student_import_batches', 0);
        $this->assertDatabaseCount('student_import_rows', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'students.imported']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'students.created']);
    }

    public function test_student_documents_require_exact_owner_and_permissions_and_download_only_as_attachment(): void
    {
        Storage::fake('local');
        $this->acting($this->admin);
        $student = $this->student($this->school, 'Synthetic Owner', 'ADM-F001');
        $neighbour = $this->student($this->school, 'Synthetic Neighbour', 'ADM-F002');
        $foreign = School::query()->create(['code' => 'phase3-other', 'name' => 'Fixture office']);
        $foreignStudent = $this->student($foreign, 'Synthetic Other', 'ADM-F003');
        $root = self::ROOT."/students/{$student}/documents";
        $document = $this->post($root, ['kind' => 'identity', 'file' => $this->pdf('Fixture proof.pdf')])
            ->assertCreated()->assertJsonPath('data.filename', 'Fixture proof.pdf')
            ->assertJsonPath('data.mime_type', 'application/pdf')->assertJsonMissingPath('data.storage_key')->json('data.id');
        $this->assertDatabaseCount('student_documents', 1);
        $storage = DB::table('attachments')->first();
        $this->assertSame('local', $storage->disk);
        $this->assertStringNotContainsString('Fixture proof.pdf', $storage->storage_key);
        Storage::disk('local')->assertExists($storage->storage_key);
        $this->post($root, ['kind' => 'identity', 'file' => UploadedFile::fake()->createWithContent('ordinary.pdf', 'Plain text')])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('student_documents', 1);
        $this->getJson(self::ROOT."/students/{$foreignStudent}/documents")->assertNotFound();
        $this->getJson(self::ROOT."/students/{$neighbour}/documents/{$document}/download")->assertNotFound();
        $this->getJson($root)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $document)
            ->assertJsonMissingPath('data.0.disk')->assertJsonMissingPath('data.0.storage_key');

        $this->acting($this->withGrants($this->school, 'Document only', ['documents.view']));
        $this->getJson($root)->assertForbidden();
        $this->acting($this->withGrants($this->school, 'Read documents', ['students.view', 'documents.view']));
        $download = $this->get($root."/{$document}/download")->assertOk()->assertDownload('Fixture proof.pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-', $download->streamedContent());
        $this->post($root, ['kind' => 'identity', 'file' => $this->pdf('Fixture 2.pdf')])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'documents.downloaded', 'subject_id' => $document]);
        $audit = DB::table('audit_logs')->where('action', 'documents.uploaded')->first();
        $this->assertStringNotContainsString('Fixture proof.pdf', $audit->context);
    }

    public function test_final_admission_document_list_is_readable_but_cannot_change(): void
    {
        Storage::fake('local');
        $this->acting($this->admin);
        $target = $this->academicTarget();
        $record = DB::table('admission_applications')->insertGetId($target + [
            'school_id' => $this->school->id, 'reference' => 'APP-F001',
            'name' => 'Synthetic Applicant', 'date_of_birth' => '2015-06-10', 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $root = self::ROOT."/admissions/{$record}/documents";
        $this->post($root, ['kind' => 'consent', 'file' => $this->pdf('Synthetic application.pdf')])->assertCreated();
        DB::table('admission_applications')->where('id', $record)->update(['status' => 'rejected']);
        $this->getJson($root)->assertOk()->assertJsonPath('meta.total', 1);
        $this->post($root, ['kind' => 'other', 'file' => $this->pdf('Late file.pdf')])->assertConflict();
        DB::table('admission_applications')->where('id', $record)->update(['status' => 'draft']);
        DB::table('academic_years')->where('id', $target['year_id'])->update(['status' => 'closed']);
        $this->getJson($root)->assertOk()->assertJsonPath('meta.total', 1);
        $this->post($root, ['kind' => 'other', 'file' => $this->pdf('Closed year.pdf')])->assertConflict();
        $this->assertDatabaseCount('admission_documents', 1);
    }

    public function test_private_image_content_must_have_real_framing_and_gets_a_safe_display_name(): void
    {
        Storage::fake('local');
        $this->acting($this->admin);
        $id = $this->student($this->school, 'Image Fixture Owner', 'ADM-F004');
        $root = self::ROOT."/students/{$id}/documents";
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2ioAAAAASUVORK5CYII=', true);
        $this->post($root, ['kind' => 'address', 'file' => UploadedFile::fake()->createWithContent('truncated.png', substr($png, 0, -12))])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post($root, ['kind' => 'address', 'file' => UploadedFile::fake()->createWithContent('Photo-fixture.png', $png)])
            ->assertCreated()->assertJsonPath('data.filename', 'Photo-fixture.png')
            ->assertJsonPath('data.mime_type', 'image/png');
        $this->assertDatabaseCount('student_documents', 1);
    }

    private function academicTarget(?int $capacity = null): array
    {
        $at = now();
        $year = DB::table('academic_years')->insertGetId([
            'school_id' => $this->school->id, 'code' => '2027-28', 'name' => 'Fixture Year',
            'status' => 'open', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01',
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $grade = DB::table('classes')->insertGetId([
            'school_id' => $this->school->id, 'code' => 'G4', 'name' => 'Fixture grade',
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $offering = DB::table('year_classes')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $year, 'class_id' => $grade,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $section = DB::table('sections')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $year, 'year_class_id' => $offering,
            'code' => 'A', 'name' => 'Fixture section', 'capacity' => $capacity,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section, 'starts_on' => '2027-08-15'];
    }

    private function csv(string $content, string $mode = 'preview', ?string $token = null, ?string $key = null): TestResponse
    {
        return $this->post(self::ROOT.'/students/import', array_filter([
            'mode' => $mode, 'file' => UploadedFile::fake()->createWithContent('fictional-students.csv', $content),
            'preview_token' => $token, 'request_key' => $key,
        ], static fn ($value) => $value !== null), ['Accept' => 'application/json']);
    }

    private function line(string $name, array $target, string $date, ?string $email = null, string $address = ''): string
    {
        $cells = [...[$name, $date], ...array_values($target), $email ?? '', '', $address];
        $encode = static fn ($s): string => '"'.str_replace('"', '""', (string) $s).'"';

        return implode(',', array_map($encode, $cells));
    }

    private function user(School $school, string $name, string $email): User
    {
        return $school->users()->create(['name' => $name, 'email' => $email, 'is_active' => true, 'password' => 'Synthetic fixture 123!'])->fresh();
    }

    private function withGrants(School $school, string $name, array $grants): User
    {
        $slug = Str::slug($name);
        $user = $this->user($school, $name, $slug.'@example.test');
        $role = $school->roles()->create(['name' => $name, 'slug' => $slug, 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('name', $grants)->pluck('id'));
        $user->roles()->attach($role);

        return $user->fresh();
    }

    private function acting(User $operator): void
    {
        $this->postJson('/logout')->assertNoContent();
        $this->postJson('/login', ['email' => $operator->email, 'password' => 'Synthetic fixture 123!'])->assertNoContent();
    }

    private function student(School $school, string $name, string $admission): int
    {
        return DB::table('students')->insertGetId([
            'school_id' => $school->id, 'admission_no' => $admission, 'name' => $name,
            'date_of_birth' => '2015-06-01', 'identity_fingerprint' => hash('sha256', $name), 'status' => 'inactive',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }
}
