<?php

namespace App\Domain\StudentIntake;

enum DocumentOwner: string
{
    case Student = 'students';
    case Application = 'admissions';

    public function table(): string
    {
        return match ($this) {
            self::Student => 'students',
            self::Application => 'admission_applications',
        };
    }

    public function documentTable(): string
    {
        return match ($this) {
            self::Student => 'student_documents',
            self::Application => 'admission_documents',
        };
    }

    public function foreignKey(): string
    {
        return match ($this) {
            self::Student => 'student_id',
            self::Application => 'application_id',
        };
    }

    public function viewPermission(): string
    {
        return match ($this) {
            self::Student => 'students.view',
            self::Application => 'admissions.view',
        };
    }

    public function updatePermission(): string
    {
        return match ($this) {
            self::Student => 'students.update',
            self::Application => 'admissions.manage',
        };
    }
}
