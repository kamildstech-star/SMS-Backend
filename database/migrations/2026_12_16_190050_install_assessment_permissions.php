<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        'exams.view' => 'Access exams within assigned scope',
        'exams.all' => 'Access all exam sections in this school',
        'exams.manage' => 'Configure assessments and request published revisions',
        'exams.mark' => 'Record marks in authorized subjects',
        'exams.submit' => 'Submit completed marks for review',
        'exams.approve' => 'Review and approve submitted results',
        'exams.publish' => 'Publish approved result revisions',
        'exams.results' => 'Read published school results and private report cards',
        'promotions.view' => 'View student promotion history',
        'promotions.manage' => 'Preview and execute student year transitions',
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
