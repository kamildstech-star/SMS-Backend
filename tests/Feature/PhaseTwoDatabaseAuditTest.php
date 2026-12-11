<?php

namespace Tests\Feature;

use App\Models\School;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseTwoDatabaseAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_uniqueness_and_protected_references_are_enforced_by_the_database(): void
    {
        $school = School::query()->create(['code' => 'school-a-fixture', 'name' => 'Synthetic School A']);
        $other = School::query()->create(['code' => 'school-b-fixture', 'name' => 'Synthetic School B']);
        $scope = ['school_id' => $school->id];
        $year = $this->year($school->id, 2028);
        $next = $this->year($school->id, 2029);
        $otherYear = $this->year($other->id, 2028);

        $this->rejected(fn () => DB::table('active_academic_years')->insert($scope + ['year_id' => $otherYear]));
        DB::table('active_academic_years')->insert($scope + ['year_id' => $year]);
        $this->rejected(fn () => DB::table('active_academic_years')->insert($scope + ['year_id' => $next]));
        DB::table('active_academic_years')->insert(['school_id' => $other->id, 'year_id' => $otherYear]);
        $this->assertDatabaseCount('active_academic_years', 2);
        $this->assertDatabaseHas('active_academic_years', $scope + ['year_id' => $year]);

        $class = DB::table('classes')->insertGetId($scope + ['code' => 'G4', 'name' => 'Synthetic Grade 4']);
        $subject = DB::table('subjects')->insertGetId($scope + ['code' => 'MATH', 'name' => 'Synthetic Math']);
        $currentContext = $scope + ['year_id' => $year];
        $nextContext = $scope + ['year_id' => $next];
        $annual = DB::table('year_classes')->insertGetId($currentContext + ['class_id' => $class]);
        $this->rejected(fn () => DB::table('year_classes')->insert($currentContext + ['class_id' => $class]));
        $otherAnnual = DB::table('year_classes')->insertGetId($nextContext + ['class_id' => $class]);
        $classScope = $currentContext + ['year_class_id' => $annual];
        $otherClassScope = $nextContext + ['year_class_id' => $otherAnnual];
        $sectionData = ['code' => 'A', 'name' => 'Synthetic Section A'];
        $section = DB::table('sections')->insertGetId($classScope + $sectionData);
        $this->rejected(fn () => DB::table('sections')->insert($classScope + $sectionData));
        $foreignSection = DB::table('sections')->insertGetId($otherClassScope + $sectionData);
        $this->assertDatabaseHas('sections', ['id' => $foreignSection] + $otherClassScope);

        $mapping = DB::table('class_subjects')->insertGetId($classScope + ['subject_id' => $subject]);
        $this->rejected(fn () => DB::table('class_subjects')->insert($classScope + ['subject_id' => $subject]));
        $foreignMapping = DB::table('class_subjects')->insertGetId($otherClassScope + ['subject_id' => $subject]);
        $staff = DB::table('staff')->insertGetId($scope + ['employee_no' => 'T01', 'name' => 'Synthetic Teacher']);
        $foreignStaff = DB::table('staff')->insertGetId(['school_id' => $other->id, 'employee_no' => 'T01', 'name' => 'Another synthetic teacher']);

        $assignmentData = $classScope + [
            'section_id' => $section, 'staff_id' => $staff, 'class_subject_id' => $mapping, 'role' => 'subject', 'starts_on' => '2028-08-02',
        ];
        foreach (['section_id' => $foreignSection, 'class_subject_id' => $foreignMapping, 'staff_id' => $foreignStaff] as $field => $id) {
            $this->rejected(fn () => DB::table('teacher_assignments')->insert(array_replace($assignmentData, [$field => $id])));
        }
        DB::table('teacher_assignments')->insert($assignmentData);
        $homeroom = array_replace($assignmentData, ['class_subject_id' => null, 'role' => 'homeroom']);
        DB::table('teacher_assignments')->insert($homeroom);
        $this->rejected(fn () => DB::table('teacher_assignments')->insert($homeroom));
        $this->assertDatabaseCount('teacher_assignments', 2);

        foreach (['classes' => $class, 'sections' => $section, 'subjects' => $subject, 'class_subjects' => $mapping,
            'staff' => $staff, 'year_classes' => $annual, 'academic_years' => $year] as $table => $id) {
            $this->rejected(fn () => DB::table($table)->where('id', $id)->delete());
            $this->assertDatabaseHas($table, ['id' => $id]);
        }
    }

    private function year(int $school, int $year): int
    {
        return DB::table('academic_years')->insertGetId([
            'school_id' => $school, 'code' => "Y{$year}", 'name' => "Synthetic year {$year}",
            'starts_on' => "{$year}-08-01", 'ends_on' => ($year + 1).'-08-01',
        ]);
    }

    private function rejected(Closure $write): void
    {
        try {
            $write();
            $this->fail('Expected an enforced foreign-key or uniqueness constraint.');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode());
        }
    }
}
