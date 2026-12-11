<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        'academics.view' => 'View academic configuration',
        'academics.manage' => 'Manage academic configuration',
        'academics.years.activate' => 'Activate academic year (School Admin only)',
        'academics.years.close' => 'Close academic year (School Admin only)',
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
