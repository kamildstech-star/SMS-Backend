<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseNineHrTest extends TestCase
{
    use RefreshDatabase;

    private const HR = '/api/v1/hr';

    private const PERMISSIONS = [
        'hr.staff.view', 'hr.staff.manage', 'hr.attendance.view', 'hr.attendance.manage',
        'hr.leave.view', 'hr.leave.manage', 'hr.leave.approve',
    ];

    private School $school;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(now('Asia/Karachi')->setDate(2028, 4, 12)->setTime(9, 0));
        $this->school = AccessCatalog::initialize();
        $adminRole = $this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail();
        foreach (self::PERMISSIONS as $permission) {
            $adminRole->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['name' => $permission], ['label' => $permission])->id]);
        }
        $this->admin = $this->user('administrator', Role::ADMINISTRATOR);
    }

    public function test_directory_reuses_academic_staff_and_limits_catalog_and_school_scope(): void
    {
        $this->getJson(self::HR.'/staff')->assertUnauthorized();
        $teacher = $this->user('teacher', 'teacher');
        $this->sign($teacher);
        $this->getJson(self::HR.'/staff')->assertForbidden();
        $this->postJson(self::HR.'/staff', [])->assertForbidden();
        $this->sign($this->admin);
        $existing = (int) $this->postJson('/api/v1/academics/staff', [
            'employee_no' => 'TEACH-1', 'name' => 'Fictional teacher', 'user_id' => $teacher->id,
        ])->assertCreated()->json('data.id');
        $department = $this->catalog('departments', 'edu', 'Fictional academics');
        $designation = $this->catalog('designations', 'lead', 'Fictional lead');
        $this->postJson(self::HR.'/departments', ['code' => 'EDU', 'name' => 'Duplicate'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson(self::HR.'/staff/'.$existing, [
            'department_id' => $department, 'designation_id' => $designation, 'hired_on' => '2028-01-01',
        ])->assertOk()->assertJsonPath('data.department_id', $department)
            ->assertJsonPath('data.designation_id', $designation)->assertJsonMissingPath('data.user_id');
        $this->patchJson(self::HR.'/staff/'.$existing, ['employee_no' => 'DIFFERENT'])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_no');
        $this->assertDatabaseHas('staff', ['id' => $existing, 'employee_no' => 'TEACH-1', 'user_id' => $teacher->id, 'is_teaching_eligible' => true]);
        $this->assertDatabaseCount('staff', 1);
        $this->assertDatabaseCount('hr_staff_details', 1);

        $this->postJson(self::HR.'/staff', ['employee_no' => 'OPS-1', 'name' => 'Fictional operations', 'is_teaching_eligible' => false])
            ->assertCreated()->assertJsonPath('data.is_teaching_eligible', false);
        $this->getJson(self::HR.'/staff?q=operations&per_page=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.employee_no', 'OPS-1');
        $this->patchJson(self::HR.'/departments/'.$department, ['is_active' => false])->assertOk();
        $this->postJson(self::HR.'/staff', ['employee_no' => 'OPS-2', 'name' => 'Fictional new', 'is_teaching_eligible' => false,
            'department_id' => $department])->assertUnprocessable()->assertJsonValidationErrors('department_id');

        $other = School::query()->create(['code' => 'HR-OTHER', 'name' => 'Fictional other school']);
        $otherStaff = StudentData::insert('staff', $other->id, ['employee_no' => 'OTHER-1', 'name' => 'Fictional other']);
        $otherDepartment = StudentData::insert('hr_departments', $other->id, ['code' => 'OTHER', 'name' => 'Other department']);
        $this->patchJson(self::HR.'/staff/'.$otherStaff, ['name' => 'Not editable'])->assertNotFound();
        $this->patchJson(self::HR.'/staff/'.$existing, ['department_id' => $otherDepartment])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->getJson(self::HR.'/staff?q=Fictional+other')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_attendance_enforces_dates_uniqueness_and_reasoned_versioned_changes(): void
    {
        $this->sign($this->admin);
        $staff = $this->staff('ATT-1');
        $payload = ['staff_id' => $staff, 'on' => '2028-04-11', 'status' => 'present'];
        $this->postJson(self::HR.'/attendance', $payload)->assertUnprocessable()->assertJsonValidationErrors('on');
        $this->postJson(self::HR.'/attendance', array_replace($payload, ['on' => '2028-04-13']))
            ->assertUnprocessable()->assertJsonValidationErrors('on');
        $payload['on'] = '2028-04-12';
        $this->postJson(self::HR.'/attendance', array_replace($payload, ['status' => 'leave']))
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $id = (int) $this->postJson(self::HR.'/attendance', $payload)->assertCreated()
            ->assertJsonPath('data.status', 'present')->assertJsonPath('data.version', 1)->json('data.id');
        $this->postJson(self::HR.'/attendance', $payload)->assertConflict();
        $this->patchJson(self::HR.'/attendance/'.$id, ['status' => 'late', 'expected_version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson(self::HR.'/attendance/'.$id, ['status' => 'late', 'expected_version' => 1, 'reason' => 'Fictional attendance review'])
            ->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson(self::HR.'/attendance/'.$id, ['status' => 'absent', 'expected_version' => 1, 'reason' => 'Stale reviewer'])
            ->assertConflict();
        $this->getJson(self::HR.'/attendance?on=2028-04-12')->assertOk()
            ->assertJsonPath('data.0.staff_id', $staff)->assertJsonPath('data.0.status', 'late')->assertJsonMissingPath('data.0.reason');
        $this->assertDatabaseCount('hr_staff_attendance', 1);
        $this->assertDatabaseHas('hr_attendance_revisions', ['attendance_id' => $id, 'status' => 'present', 'version' => 1]);
        $this->assertDatabaseHas('hr_attendance_revisions', ['attendance_id' => $id, 'previous_status' => 'present', 'status' => 'late',
            'version' => 2, 'reason' => 'Fictional attendance review']);
        $this->assertDatabaseCount('student_attendance_records', 0);
    }

    public function test_independent_leave_review_preserves_history_and_does_not_create_attendance_or_payments(): void
    {
        $this->sign($this->admin);
        $staff = $this->staff('LEAVE-1');
        $type = $this->catalog('leave-types', 'casual', 'Fictional casual leave');
        $request = ['staff_id' => $staff, 'leave_type_id' => $type, 'starts_on' => '2028-04-12', 'ends_on' => '2028-04-14',
            'reason' => 'Synthetic internal reason'];
        $id = (int) $this->postJson(self::HR.'/leave-requests', $request)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $review = ['expected_version' => 1, 'status' => 'approved', 'reason' => 'Synthetic review'];
        $this->postJson(self::HR.'/leave-requests/'.$id.'/review', $review)->assertForbidden();
        $this->postJson(self::HR.'/leave-requests', $request)->assertConflict();
        $this->patchJson(self::HR.'/staff/'.$staff, ['is_active' => false])->assertConflict();
        $this->patchJson(self::HR.'/leave-types/'.$type, ['is_active' => false])->assertConflict();
        $other = $this->user('accountant', 'accountant');
        $this->sign($other);
        $this->getJson(self::HR.'/leave-requests')->assertForbidden();
        $this->postJson(self::HR.'/leave-requests/'.$id.'/review', $review)->assertForbidden();

        $linked = $this->user('leave-owner', Role::ADMINISTRATOR);
        $this->sign($this->admin);
        $this->patchJson('/api/v1/academics/staff/'.$staff, ['user_id' => $linked->id])->assertOk();
        $this->sign($linked);
        $this->postJson(self::HR.'/leave-requests/'.$id.'/review', $review)->assertForbidden();

        $reviewer = $this->user('reviewer', Role::ADMINISTRATOR);
        $this->sign($reviewer);
        $this->postJson(self::HR.'/leave-requests/'.$id.'/review', array_replace($review, ['expected_version' => 2]))->assertConflict();
        $this->postJson(self::HR.'/leave-requests/'.$id.'/review', $review)->assertOk()
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.status', 'approved');
        $this->postJson(self::HR.'/leave-requests/'.$id.'/review', $review)->assertConflict();
        $this->assertDatabaseCount('hr_staff_attendance', 0);
        $this->assertDatabaseCount('fee_payments', 0);

        $mark = ['staff_id' => $staff, 'on' => '2028-04-12', 'status' => 'present'];
        $this->postJson(self::HR.'/attendance', $mark)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson(self::HR.'/attendance', array_replace($mark, ['status' => 'leave']))
            ->assertCreated()->assertJsonPath('data.leave_request_id', $id);
        $this->getJson(self::HR.'/leave-requests?status=approved')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseHas('hr_leave_requests', ['id' => $id, 'requested_by' => $this->admin->id, 'reviewed_by' => $reviewer->id]);
        $this->assertStringNotContainsString('Synthetic internal reason', (string) DB::table('audit_logs')->where('action', 'hr.leave.requested')->value('context'));
    }

    private function user(string $name, string $role): User
    {
        $person = $this->school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@hr.example.test',
            'password' => 'Fictional phase nine passphrase for tests.', 'is_active' => true])->refresh();
        $person->roles()->attach($this->school->roles()->where('slug', $role)->firstOrFail());

        return $person;
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->fresh(), 'web');
    }

    private function staff(string $number): int
    {
        return (int) $this->postJson(self::HR.'/staff', [
            'employee_no' => $number, 'name' => 'Fictional '.$number, 'is_teaching_eligible' => false, 'hired_on' => '2028-04-12',
        ])->assertCreated()->json('data.id');
    }

    private function catalog(string $path, string $code, string $name): int
    {
        return (int) $this->postJson(self::HR.'/'.$path, ['code' => $code, 'name' => $name])->assertCreated()->json('data.id');
    }
}
