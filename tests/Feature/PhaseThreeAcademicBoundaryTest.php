<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Students\StudentRecords;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PhaseThreeAcademicBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_academic_year_cannot_be_shortened_past_registered_placements(): void
    {
        $school = AccessCatalog::initialize();
        $admin = $school->users()->create([
            'name' => 'Fictional Registrar',
            'email' => 'academic-boundary@example.test',
            'password' => bin2hex(random_bytes(18)),
            'is_active' => true,
        ]);
        $admin->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $admin->refresh();
        $academics = app(AcademicCatalog::class);
        $year = $academics->save($admin, AcademicResource::Years, null, [
            'name' => 'Fictional Year', 'code' => 'YR1', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01',
        ]);
        $class = $academics->save($admin, AcademicResource::Classes, null, ['name' => 'Fictional Class', 'code' => 'C1']);
        $offering = $academics->save($admin, AcademicResource::YearClasses, null, ['year_id' => $year['id'], 'class_id' => $class['id']]);
        $section = $academics->save($admin, AcademicResource::Sections, null, [
            'year_id' => $year['id'], 'year_class_id' => $offering['id'], 'code' => 'A', 'name' => 'Fictional Section',
        ]);
        $students = app(StudentRecords::class);
        $student = $students->save($admin, null, ['name' => 'Fictional Student', 'date_of_birth' => '2017-02-14']);
        $students->enroll($admin, $student['id'], [
            'year_id' => $year['id'], 'year_class_id' => $offering['id'], 'section_id' => $section['id'], 'starts_on' => '2029-06-01',
        ]);

        try {
            $academics->save($admin, AcademicResource::Years, $year['id'], ['ends_on' => '2029-05-01']);
            $this->fail('Year dates must preserve all existing assignments and placements.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('ends_on', $error->errors());
        }
        $this->assertDatabaseHas('academic_years', ['id' => $year['id'], 'ends_on' => '2029-08-01']);
        $this->assertDatabaseHas('enrollment_placements', ['student_id' => $student['id'], 'section_id' => $section['id'], 'starts_on' => '2029-06-01']);
    }
}
