<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        'attendance.view' => 'Access attendance workspace',
        'attendance.all' => 'Access all attendance sections in this school',
        'attendance.mark' => 'Create and mark attendance drafts',
        'attendance.submit' => 'Submit completed attendance registers',
        'attendance.lock' => 'Lock submitted attendance registers',
        'attendance.correct' => 'Request recorded attendance corrections',
        'attendance.correct.review' => 'Review attendance corrections',
        'attendance.leave.request' => 'Record student leave requests',
        'attendance.leave.review' => 'Review student leave requests',
        'attendance.reports' => 'Read attendance reports in authorized sections',
        'attendance.override-holiday' => 'Record attendance on a calendar holiday with a reason',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (self::PERMISSIONS as $name => $label) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
            }
            $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
            DB::table('roles')->where('slug', 'school-admin')->where('is_system', true)->chunkById(100, function ($roles) use ($ids): void {
                foreach ($roles as $role) {
                    DB::table('permission_role')->insertOrIgnore($ids->map(fn ($id) => [
                        'role_id' => $role->id, 'permission_id' => $id,
                    ])->all());
                }
            });
        }, 3);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }, 3);
    }
};
