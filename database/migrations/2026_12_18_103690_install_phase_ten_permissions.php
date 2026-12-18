<?php

use App\Domain\SchoolOperations\PhaseTenPermissions;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (PhaseTenPermissions::CAPABILITIES as $name => $label) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
            }

            $default = array_diff(array_keys(PhaseTenPermissions::CAPABILITIES), PhaseTenPermissions::EXPLICIT_ONLY);
            $permissionIds = DB::table('permissions')->whereIn('name', $default)->pluck('id');
            DB::table('roles')->where('is_system', true)->where('slug', Role::ADMINISTRATOR)
                ->chunkById(100, function ($roles) use ($permissionIds): void {
                    foreach ($roles as $role) {
                        DB::table('permission_role')->insertOrIgnore($permissionIds
                            ->map(fn ($id) => ['role_id' => $role->id, 'permission_id' => $id])->all());
                    }
                });
        }, 3);
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(PhaseTenPermissions::CAPABILITIES))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
