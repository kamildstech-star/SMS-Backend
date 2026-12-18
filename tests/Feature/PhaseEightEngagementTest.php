<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Portal\PortalAcademicAlertSource;
use App\Domain\Portal\PortalPermissions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PhaseEightEngagementTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n% Synthetic Phase Eight submission test fixture\n%%EOF\n";

    private School $school;

    private User $office;

    private User $teacher;

    private User $otherTeacher;

    private User $parent;

    private User $secondParent;

    private User $pupil;

    private User $outsider;

    private int $year;

    private int $class;

    private int $section;

    private int $otherSection;

    private int $course;

    private int $child;

    private int $otherChild;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2028-07-20T08:00:00Z'));
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->school = AccessCatalog::initialize();
        $this->office = $this->actor('engage-office', Role::ADMINISTRATOR);
        $this->teacher = $this->actor('engage-teacher', 'teacher');
        $this->otherTeacher = $this->actor('engage-other-teacher', 'teacher');
        $grants = Permission::query()->whereIn('name', ['homework.view', 'homework.manage', PortalPermissions::ANNOUNCEMENTS])->pluck('id');
        $this->school->roles()->where('slug', 'teacher')->firstOrFail()->permissions()->syncWithoutDetaching($grants);
        $this->parent = $this->actor('engage-parent', 'parent');
        $this->secondParent = $this->actor('engage-second-parent', 'parent');
        $this->pupil = $this->actor('engage-pupil', 'student');
        $this->outsider = $this->actor('engage-other-pupil', 'student');

        $this->sign($this->office);
        $this->year = $this->id('/academics/years', ['code' => 'Y27', 'name' => 'Fictional year', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $base = $this->id('/academics/classes', ['code' => 'C-7', 'name' => 'Fictional grade']);
        $this->class = $this->id('/academics/year-classes', ['year_id' => $this->year, 'class_id' => $base]);
        $scope = ['year_id' => $this->year, 'year_class_id' => $this->class];
        $this->section = $this->id('/academics/sections', $scope + ['code' => 'A', 'name' => 'Fictional classroom A']);
        $this->otherSection = $this->id('/academics/sections', $scope + ['code' => 'B', 'name' => 'Fictional classroom B']);
        $this->id('/academics/terms', ['year_id' => $this->year, 'code' => 'T1', 'name' => 'Fictional term', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $this->postJson('/api/v1/academics/years/'.$this->year.'/activate', ['expected_current_year_id' => null])->assertOk();
        $subject = $this->id('/academics/subjects', ['code' => 'M1', 'name' => 'Fictional maths']);
        $this->course = $this->id('/academics/class-subjects', $scope + ['subject_id' => $subject]);
        foreach ([[$this->teacher, $this->section], [$this->otherTeacher, $this->otherSection]] as [$teacher, $section]) {
            $staff = DB::table('staff')->insertGetId(['school_id' => $this->school->id, 'name' => $teacher->name, 'employee_no' => 'E'.$teacher->id,
                'user_id' => $teacher->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('teacher_assignments')->insert($scope + ['school_id' => $this->school->id, 'section_id' => $section, 'class_subject_id' => $this->course,
                'staff_id' => $staff, 'role' => 'subject', 'starts_on' => '2027-08-01', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->child = $this->enroll('Engage child', $this->section);
        $this->otherChild = $this->enroll('Unrelated child', $this->otherSection);
        $this->id('/portal-identities', ['user_id' => $this->pupil->id, 'student_id' => $this->child, 'reason' => 'Verified fictional self account']);
        $this->id('/portal-identities', ['user_id' => $this->outsider->id, 'student_id' => $this->otherChild, 'reason' => 'Verified unrelated fictional account']);
        foreach ([$this->parent, $this->secondParent] as $guardianAccount) {
            $guardian = $this->id('/guardians', ['name' => $guardianAccount->name]);
            $link = $this->id("/students/{$this->child}/guardians", ['guardian_id' => $guardian, 'relationship' => 'Guardian']);
            $this->postJson("/api/v1/students/{$this->child}/guardians/{$link}/verify", ['reason' => 'Verified fictional relationship', 'method' => 'school_record'])->assertOk();
            $this->id('/portal-identities', ['user_id' => $guardianAccount->id, 'guardian_id' => $guardian, 'reason' => 'Verified fictional guardian account']);
        }
    }

    public function test_linked_student_submits_once_and_the_teacher_reviews_without_double_counting(): void
    {
        Storage::fake('local');
        $this->sign($this->teacher);
        $id = $this->id('/homework', ['year_id' => $this->year, 'section_id' => $this->section, 'class_subject_id' => $this->course,
            'title' => 'Fictional calculations', 'instructions' => 'Complete the synthetic worksheet.', 'due_on' => '2028-07-20']);
        $office = '/api/v1/homework/'.$id;
        $handout = $this->post($office.'/attachments', ['expected_version' => 1, 'file' => $this->file('synthetic-handout.pdf')])
            ->assertCreated()->json('data.attachments.0.id');
        $portal = "/api/v1/portal/children/{$this->child}/homework";
        $this->sign($this->pupil);
        $this->getJson($portal)->assertOk()->assertJsonCount(0, 'data');
        $this->get($portal."/{$id}/attachments/{$handout}")->assertNotFound();
        $this->sign($this->teacher);
        $this->postJson($office.'/publish', ['expected_version' => 2])->assertOk()->assertJsonPath('data.completion.total', 1);
        $this->travelTo(CarbonImmutable::parse('2028-07-21T08:00:00Z'));
        $this->sign($this->parent);
        $this->getJson($portal)->assertOk()->assertJsonPath('data.0.can_submit', false);
        $this->post($portal."/{$id}/submission", ['file' => $this->file()])->assertForbidden();
        $this->assertSame(self::PDF, $this->get($portal."/{$id}/attachments/{$handout}")->assertOk()->streamedContent());
        $this->sign($this->outsider);
        $this->getJson($portal)->assertNotFound();
        $this->get("/api/v1/portal/children/{$this->otherChild}/homework/{$id}/attachments/{$handout}")->assertNotFound();
        $this->sign($this->pupil);
        $this->getJson($portal)->assertOk()->assertJsonPath('data.0.can_submit', true);
        $this->post($portal."/{$id}/submission", ['file' => $this->file()])->assertCreated()->assertJsonPath('data.work.status', 'received')
            ->assertJsonPath('data.work.late', true)->assertJsonPath('data.can_submit', false)->assertJsonMissingPath('data.work.online.key');
        $this->post($portal."/{$id}/submission", ['file' => $this->file()])->assertCreated();
        $this->assertDatabaseCount('portal_homework_uploads', 1);
        $this->assertDatabaseCount('homework_receipts', 1);
        $this->assertSame(self::PDF, $this->get($portal."/{$id}/submission")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->streamedContent());
        $staff = $office.'/portal-submissions';
        $this->sign($this->otherTeacher);
        $this->getJson($staff)->assertNotFound();
        $this->get($staff.'/'.$this->child.'/file')->assertNotFound();
        $this->sign($this->teacher);
        $row = $this->getJson($staff)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($this->child, $row['student_id']);
        $this->assertSame(self::PDF, $this->get($staff.'/'.$this->child.'/file')->assertOk()->streamedContent());
        $this->getJson($office.'/submissions')->assertOk()->assertJsonPath('data.0.source', 'online');
        $this->putJson($office.'/submissions/'.$this->child, ['expected_version' => $row['assignment_version'], 'received_on' => '2028-07-21', 'score' => 99])->assertConflict();
        $this->putJson($staff.'/'.$this->child, ['expected_version' => $row['assignment_version'], 'score' => 0, 'feedback' => '0'])
            ->assertOk()->assertJsonPath('data.score', 0)->assertJsonPath('data.feedback', '0')->assertJsonPath('data.status', 'reviewed');
        $this->getJson($office)->assertOk()->assertJsonPath('data.completion.received', 1)->assertJsonPath('data.completion.reviewed', 1);
        $this->sign($this->parent);
        $this->getJson($portal)->assertOk()->assertJsonPath('data.0.work.score', 0);
    }

    public function test_homework_alert_sources_use_frozen_receipts_and_exclude_history_and_unrelated_pupils(): void
    {
        $this->sign($this->teacher);
        $id = $this->id('/homework', ['year_id' => $this->year, 'section_id' => $this->section, 'class_subject_id' => $this->course,
            'title' => 'Synthetic alert assignment', 'instructions' => 'Fictional worksheet.', 'due_on' => '2028-07-23']);
        $path = '/api/v1/homework/'.$id;
        $cutoff = now()->toDateTimeString();
        $this->assertSame([], iterator_to_array(PortalAcademicAlertSource::candidates($cutoff)));
        $this->travel(1)->seconds();
        $this->postJson($path.'/publish', ['expected_version' => 1])->assertOk();

        $rows = iterator_to_array(PortalAcademicAlertSource::candidates($cutoff));
        $receipt = DB::table('homework_receipts')->where('homework_id', $id)->sole();
        $this->assertSame([['school_id' => $this->school->id, 'type' => PortalAcademicAlertSource::HOMEWORK,
            'subject_id' => (int) $receipt->id, 'student_id' => $this->child]], $rows);
        $this->assertTrue(PortalAcademicAlertSource::visible((object) $rows[0]));
        $this->assertFalse(PortalAcademicAlertSource::visible((object) array_replace($rows[0], ['student_id' => $this->otherChild])));
        $this->assertFalse(PortalAcademicAlertSource::visible((object) array_replace($rows[0], ['school_id' => $this->school->id + 1])));
        $this->assertSame([], iterator_to_array(PortalAcademicAlertSource::candidates(now()->toDateTimeString())));

        DB::table('portal_alert_rollout')->where('id', 1)->update(['starts_at' => $cutoff]);
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->assertSame([], iterator_to_array(PortalAcademicAlertSource::candidates($cutoff)));
        $this->assertDatabaseCount('portal_notification_events', 1);
        $this->assertDatabaseCount('portal_notification_attempts', 1);

        $feed = '/api/v1/portal/notifications';
        foreach ([$this->parent, $this->secondParent, $this->pupil] as $recipient) {
            $this->sign($recipient);
            $this->getJson($feed)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.title', 'Homework published');
        }
        $this->sign($this->outsider);
        $this->getJson($feed)->assertOk()->assertJsonCount(0, 'data');
        $this->sign($this->teacher);
        $this->getJson($feed)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_care_responses_and_notices_are_scoped_and_targeted(): void
    {
        $care = "/api/v1/portal/children/{$this->child}/care";
        $this->sign($this->parent);
        $meeting = $this->postJson($care, ['kind' => 'meeting', 'subject' => 'Fictional meeting request', 'message' => 'Request a date to discuss work.', 'starts_on' => '2028-07-23'])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson($care, ['kind' => 'leave', 'subject' => 'Fictional leave', 'message' => 'Synthetic reason', 'starts_on' => '2028-07-24', 'ends_on' => '2028-07-25'])
            ->assertCreated()->assertJsonPath('data.kind', 'leave');
        $this->sign($this->secondParent);
        $this->getJson($care)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/portal-office/care')->assertForbidden();
        $this->sign($this->pupil);
        $this->postJson($care, ['kind' => 'meeting', 'subject' => 'Fictional pupil request', 'message' => 'Synthetic reason', 'starts_on' => '2028-07-23'])->assertForbidden();
        $this->sign($this->office);
        $this->getJson('/api/v1/portal-office/care?kind=meeting')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson('/api/v1/portal-office/care/'.$meeting, ['expected_version' => 1, 'status' => 'approved', 'staff_response' => 'Please see the office for instructions.'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $notice = '/api/v1/portal-office/announcements';
        $family = $this->postJson($notice, ['title' => 'Fictional class notice', 'body' => 'Visible to assigned families.', 'audience' => 'family', 'section_id' => $this->section])
            ->assertCreated()->json('data.id');
        $staff = $this->postJson($notice, ['title' => 'Fictional staff notice', 'body' => 'Visible to assigned staff.', 'audience' => 'staff', 'section_id' => $this->section])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('portal_notification_events', ['school_id' => $this->school->id, 'subject_id' => $family, 'type' => 'announcement.published']);
        $this->sign($this->parent);
        $this->getJson($care)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.status', 'approved');
        $this->getJson('/api/v1/portal/announcements')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $family);
        $this->sign($this->outsider);
        $this->getJson('/api/v1/portal/announcements')->assertOk()->assertJsonCount(0, 'data');
        $this->sign($this->teacher);
        $this->getJson('/api/v1/portal/announcements')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $staff);
        $this->sign($this->otherTeacher);
        $this->getJson('/api/v1/portal/announcements')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_existing_paper_receipt_already_counts_and_guardian_revocation_blocks_the_file(): void
    {
        Storage::fake('local');
        $this->sign($this->teacher);
        $id = $this->id('/homework', ['year_id' => $this->year, 'section_id' => $this->section, 'class_subject_id' => $this->course,
            'title' => 'Synthetic paper exercise', 'instructions' => 'Complete the exercise on paper.', 'due_on' => '2028-07-20']);
        $path = '/api/v1/homework/'.$id;
        $handout = $this->post($path.'/attachments', ['expected_version' => 1, 'file' => $this->file()])
            ->assertCreated()->json('data.attachments.0.id');
        $this->postJson($path.'/publish', ['expected_version' => 2])->assertOk();
        $this->putJson($path.'/submissions/'.$this->child, ['expected_version' => 3, 'received_on' => '2028-07-20', 'score' => 88])
            ->assertOk()->assertJsonPath('data.completion.received', 1);
        $portal = "/api/v1/portal/children/{$this->child}/homework";
        $this->sign($this->pupil);
        $this->getJson($portal)->assertOk()->assertJsonPath('data.0.can_submit', false)->assertJsonPath('data.0.work.score', 88);
        $this->post($portal."/{$id}/submission", ['file' => $this->file()])->assertConflict();
        $this->assertDatabaseCount('homework_receipts', 1);
        $this->assertDatabaseCount('portal_homework_uploads', 0);
        $this->sign($this->parent);
        $handoutPath = $portal."/{$id}/attachments/{$handout}";
        $this->get($handoutPath)->assertOk();
        $this->sign($this->office);
        $guardian = DB::table('portal_identities')->where('user_id', $this->parent->id)->value('guardian_id');
        $link = DB::table('student_guardians')->where('student_id', $this->child)->where('guardian_id', $guardian)->value('id');
        $this->postJson("/api/v1/students/{$this->child}/guardians/{$link}/revoke", ['reason' => 'Fictional revocation'])
            ->assertOk();
        $this->sign($this->parent);
        $this->getJson($portal)->assertNotFound();
        $this->get($handoutPath)->assertNotFound();
        $this->sign($this->secondParent);
        $this->get($handoutPath)->assertOk();
    }

    private function actor(string $name, string $role): User
    {
        $actor = $this->school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@phase8.example.test',
            'password' => 'Fictional isolated account password!', 'is_active' => true]);
        $actor->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $actor;
    }

    private function sign(User $actor): void
    {
        $this->flushSession();
        $actor = $actor->fresh();
        $this->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');
    }

    private function id(string $path, array $data): int
    {
        return (int) $this->postJson('/api/v1'.$path, $data)->assertCreated()->json('data.id');
    }

    private function enroll(string $name, int $section): int
    {
        $id = $this->id('/students', ['name' => 'Fictional '.$name, 'date_of_birth' => '2017-03-11']);
        $this->postJson("/api/v1/students/{$id}/enrollments", ['year_id' => $this->year, 'year_class_id' => $this->class,
            'section_id' => $section, 'starts_on' => '2027-08-01'])->assertCreated();

        return $id;
    }

    private function file(string $name = 'fictional-answer.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }
}
