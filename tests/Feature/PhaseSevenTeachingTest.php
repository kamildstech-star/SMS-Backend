<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PhaseSevenTeachingTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private School $school;

    private User $admin;

    private User $teacher;

    private User $cover;

    private int $teacherId;

    private int $coverId;

    private int $year;

    private int $class;

    private int $a;

    private int $b;

    private int $subject;

    private int $pupil;

    private int $otherPupil;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(now('UTC')->setDate(2028, 11, 30)->setTime(11, 0));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->user('office', Role::ADMINISTRATOR);
        $this->teacher = $this->user('english', 'teacher');
        $this->cover = $this->user('cover', 'teacher');
        $this->school->roles()->where('slug', 'teacher')->firstOrFail()->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('name', ['timetable.view', 'homework.view', 'homework.manage', 'teacher_workspace.view'])->pluck('id'));
        $this->year = $this->insert('academic_years', ['code' => 'Y28', 'name' => 'Synthetic Year', 'status' => 'open',
            'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01']);
        DB::table('active_academic_years')->insert(['school_id' => $this->school->id, 'year_id' => $this->year]);
        $base = $this->insert('classes', ['code' => 'G5', 'name' => 'Grade Five']);
        $this->class = $this->insert('year_classes', ['year_id' => $this->year, 'class_id' => $base]);
        $this->a = $this->insert('sections', ['year_id' => $this->year, 'year_class_id' => $this->class, 'code' => 'A', 'name' => 'Section A']);
        $this->b = $this->insert('sections', ['year_id' => $this->year, 'year_class_id' => $this->class, 'code' => 'B', 'name' => 'Section B']);
        $english = $this->insert('subjects', ['code' => 'EN', 'name' => 'English']);
        $this->subject = $this->insert('class_subjects', ['year_id' => $this->year, 'year_class_id' => $this->class, 'subject_id' => $english]);
        $this->teacherId = $this->insert('staff', ['name' => 'Fictional English teacher', 'employee_no' => 'T1', 'user_id' => $this->teacher->id]);
        $this->coverId = $this->insert('staff', ['name' => 'Fictional cover teacher', 'employee_no' => 'T2', 'user_id' => $this->cover->id]);
        $this->assign($this->teacherId, $this->a);
        $this->assign($this->coverId, $this->b);
        $this->pupil = $this->pupil('A', $this->a);
        $this->otherPupil = $this->pupil('B', $this->b);
    }

    public function test_week_timetable_rejects_overlapping_conflicts_and_dated_cover_preserves_scope(): void
    {
        $this->sign($this->admin);
        $url = self::API.'/timetable';
        $roomA = $this->postJson($url.'/rooms', ['code' => 'a', 'name' => 'Room A'])->assertCreated()->json('data.id');
        $this->postJson($url.'/rooms', ['code' => 'A', 'name' => 'Duplicate'])->assertUnprocessable();
        $roomB = $this->postJson($url.'/rooms', ['code' => 'B', 'name' => 'Room B'])->assertCreated()->json('data.id');
        $period = $this->postJson($url.'/periods', ['name' => 'First', 'starts_at' => '08:00', 'ends_at' => '08:45'])->assertCreated()->json('data.id');
        $overlap = $this->postJson($url.'/periods', ['name' => 'Overlapping', 'starts_at' => '08:30', 'ends_at' => '09:30'])->assertCreated()->json('data.id');
        $adjacent = $this->postJson($url.'/periods', ['name' => 'Adjacent', 'starts_at' => '08:45', 'ends_at' => '09:30'])->assertCreated()->json('data.id');
        $break = $this->postJson($url.'/periods', ['name' => 'Break', 'starts_at' => '09:30', 'ends_at' => '10:00', 'is_break' => true])->assertCreated()->json('data.id');
        $this->getJson($url.'/options')->assertOk()->assertJsonPath('data.current_year_id', $this->year)->assertJsonCount(4, 'data.periods');
        $a = ['year_id' => $this->year, 'section_id' => $this->a, 'class_subject_id' => $this->subject,
            'teacher_id' => $this->teacherId, 'room_id' => $roomA, 'period_id' => $period, 'weekday' => 1];
        $b = array_replace($a, ['section_id' => $this->b, 'teacher_id' => $this->coverId]);
        $this->postJson($url, array_replace($a, ['period_id' => $break]))->assertUnprocessable();
        $one = $this->postJson($url, $a)->assertCreated()->assertJsonPath('data.starts_at', '08:00')->json('data');
        $this->postJson($url, array_replace($b, ['period_id' => $overlap]))->assertConflict();
        $this->assign($this->teacherId, $this->b);
        $this->postJson($url, array_replace($b, ['teacher_id' => $this->teacherId, 'room_id' => $roomB, 'period_id' => $overlap]))->assertConflict();
        $this->postJson($url, array_replace($a, ['room_id' => $roomB, 'period_id' => $overlap]))->assertConflict();
        $two = $this->postJson($url, array_replace($b, ['room_id' => $roomB]))->assertCreated()->json('data');
        $edge = $this->postJson($url, array_replace($b, ['room_id' => $roomB, 'period_id' => $adjacent]))->assertCreated()->json('data');
        $this->patchJson($url.'/periods/'.$period, ['starts_at' => '08:10'])->assertConflict();
        $this->deleteJson($url.'/'.$edge['id'], ['expected_version' => 2])->assertConflict();
        $sub = ['expected_version' => 1, 'teacher_id' => $this->coverId, 'on' => '2028-12-04', 'reason' => 'Synthetic cover'];
        $this->putJson($url.'/'.$one['id'].'/substitution', $sub)->assertConflict();
        $this->deleteJson($url.'/'.$two['id'], ['expected_version' => 1])->assertOk();
        $this->putJson($url.'/'.$one['id'].'/substitution', $sub)->assertOk()->assertJsonPath('data.substitution.teacher_id', $this->coverId);
        $this->postJson($url, array_replace($b, ['room_id' => $roomB, 'period_id' => $overlap]))->assertConflict();
        $this->sign($this->cover);
        $this->getJson($url.'?on=2028-12-04')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.substitution.teacher_id', $this->coverId);
        $this->getJson($url.'?on=2028-12-11')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($url, $b)->assertForbidden();
        $this->sign($this->admin);
        $this->deleteJson($url.'/'.$one['id'].'/substitution', ['on' => '2028-12-04', 'expected_version' => 2])->assertOk();
        $this->insert('school_holidays', ['year_id' => $this->year, 'kind' => 'holiday', 'name' => 'Synthetic holiday',
            'starts_on' => '2028-12-11', 'ends_on' => '2028-12-12']);
        $this->getJson($url.'?on=2028-12-11')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($url.'/'.$one['id'].'/substitution', array_replace($sub, ['on' => '2028-12-11', 'expected_version' => 3]))->assertUnprocessable();
    }

    public function test_assigned_teacher_publishes_private_homework_and_records_offline_completion(): void
    {
        Storage::fake('local');
        $url = self::API.'/homework';
        $this->sign($this->teacher);
        $data = ['year_id' => $this->year, 'section_id' => $this->a, 'class_subject_id' => $this->subject,
            'title' => 'Synthetic practice', 'instructions' => 'Complete questions one and two.', 'due_on' => '2028-12-01'];
        $this->postJson($url, array_replace($data, ['section_id' => $this->b]))->assertForbidden();
        $id = $this->postJson($url, $data)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $path = $url.'/'.$id;
        $this->getJson($path.'/submissions')->assertConflict();
        $bytes = "%PDF-1.4\n%dummy document fixture\n%%EOF\n";
        $document = UploadedFile::fake()->createWithContent('synthetic.pdf', $bytes);
        $file = $this->post($path.'/attachments', ['expected_version' => 1, 'file' => $document])->assertCreated()
            ->assertJsonPath('data.version', 2)->assertJsonMissingPath('data.attachments.0.key')->json('data.attachments.0.id');
        $attachment = $path.'/attachments/'.$file;
        $download = $this->get($attachment)->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($bytes, $download->streamedContent());
        $this->sign($this->cover);
        $this->getJson($path)->assertNotFound();
        $this->get($attachment)->assertNotFound();
        $this->sign($this->teacher);
        $this->postJson($path.'/publish', ['expected_version' => 1])->assertConflict();
        $this->postJson($path.'/publish', ['expected_version' => 2])->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.version', 3);
        $this->deleteJson($attachment, ['expected_version' => 3])->assertConflict();
        $this->getJson($path.'/submissions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'not_received');
        $this->travelTo(now('UTC')->setDate(2028, 12, 2)->setTime(11, 0));
        $receipt = ['expected_version' => 3, 'received_on' => '2028-12-02', 'score' => 85, 'feedback' => 'Synthetic feedback'];
        $this->putJson($path.'/submissions/'.$this->otherPupil, $receipt)->assertNotFound();
        $this->putJson($path.'/submissions/'.$this->pupil, $receipt)->assertOk()->assertJsonPath('data.version', 4);
        $this->getJson($path.'/submissions')->assertOk()->assertJsonPath('data.0.status', 'reviewed')
            ->assertJsonPath('data.0.student_id', $this->pupil)->assertJsonPath('data.0.score', 85)->assertJsonPath('data.0.late', true);
        $this->postJson($path.'/close', ['expected_version' => 4])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertDatabaseCount('homework_receipts', 1);
        $this->getJson(self::API.'/teacher-workspace')->assertOk()->assertJsonCount(1, 'data.classes')->assertJsonPath('data.student_total', 1)
            ->assertJsonPath('data.students.0.id', $this->pupil)->assertJsonPath('data.homework.0.id', $id);
        $this->sign($this->user('pupil', 'student'));
        $this->get($attachment)->assertForbidden();
        $this->getJson($path.'/submissions')->assertForbidden();
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }

    private function user(string $name, string $role): User
    {
        $user = $this->school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@phase7.example.test',
            'password' => 'Synthetic Teaching Fixture Passphrase!', 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $user;
    }

    private function insert(string $table, array $values): int
    {
        return DB::table($table)->insertGetId($values + ['school_id' => $this->school->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function assign(int $staff, int $section): void
    {
        $this->insert('teacher_assignments', ['year_id' => $this->year, 'year_class_id' => $this->class, 'section_id' => $section,
            'staff_id' => $staff, 'class_subject_id' => $this->subject, 'role' => 'subject', 'starts_on' => '2028-08-01']);
    }

    private function pupil(string $code, int $section): int
    {
        $id = $this->insert('students', ['admission_no' => 'P7-'.$code, 'name' => 'Fictional Pupil '.$code,
            'date_of_birth' => '2017-01-01', 'identity_fingerprint' => hash('sha256', 'phase 7 '.$code), 'status' => 'active']);
        $enrollment = $this->insert('enrollments', ['year_id' => $this->year, 'student_id' => $id, 'starts_on' => '2028-08-01']);
        $this->insert('enrollment_placements', ['year_id' => $this->year, 'year_class_id' => $this->class, 'section_id' => $section,
            'student_id' => $id, 'enrollment_id' => $enrollment, 'starts_on' => '2028-08-01', 'cause' => 'admission', 'created_by' => $this->admin->id]);

        return $id;
    }
}
