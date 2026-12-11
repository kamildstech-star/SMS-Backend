<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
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

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::PERMISSIONS as $name => $label) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
            }
            $permissionIds = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
            DB::table('roles')->where('slug', 'school-admin')->where('is_system', true)->orderBy('id')->chunkById(100, function ($roles) use ($permissionIds) {
                foreach ($roles as $role) {
                    DB::table('permission_role')->insertOrIgnore($permissionIds->map(fn ($id) => [
                        'role_id' => $role->id, 'permission_id' => $id,
                    ])->all());
                }
            });
        }, 3);
    }

    public function down(): void
    {
        DB::transaction(function () {
            $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }, 3);
    }
};
