<?php

namespace App\Domain\Students;

use App\Models\User;

final class StudentAccess
{
    public const CAPABILITIES = [
        'admissions.view' => 'View admissions and enquiries',
        'admissions.manage' => 'Draft admissions and manage enquiries',
        'admissions.review' => 'Review submitted applications',
        'admissions.approve' => 'Approve and convert admissions',
        'admissions.reject' => 'Reject reviewed admissions',
        'students.view' => 'View student records and enrollment history',
        'students.create' => 'Create student records',
        'students.update' => 'Edit student identity and contact details',
        'students.import' => 'Preview and import student CSV data',
        'enrollments.manage' => 'Create annual enrollments',
        'enrollments.transfer' => 'Transfer student placements',
        'enrollments.withdraw' => 'Withdraw a student',
        'enrollments.graduate' => 'Record graduation',
        'guardians.view' => 'View guardians and student relationships',
        'guardians.manage' => 'Create and edit guardian records',
        'guardians.links.manage' => 'Manage student guardian relationships',
        'guardians.links.verify' => 'Record staff verification or revoke a relationship',
        'documents.view' => 'List and download permitted private documents',
        'documents.manage' => 'Upload permitted private documents',
    ];

    public static function require(User $actor, string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            abort_unless($actor->allows($permission), 403, 'You do not have access to this action.');
        }
    }
}
