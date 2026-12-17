<?php

use App\Domain\Portal\PortalPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (PortalPermissions::CAPABILITIES as $name => $label) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
            }
            $permissions = DB::table('permissions')->whereIn('name', array_keys(PortalPermissions::CAPABILITIES))->pluck('id', 'name');
            DB::table('roles')->where('is_system', true)
                ->whereIn('slug', ['school-admin', ...PortalPermissions::FAMILY_ROLES])
                ->chunkById(100, function ($roles) use ($permissions): void {
                    foreach ($roles as $role) {
                        $keys = $role->slug === 'school-admin' ? $permissions->except(PortalPermissions::VIEW)->values() : collect([$permissions[PortalPermissions::VIEW]]);
                        DB::table('permission_role')->insertOrIgnore($keys->map(fn ($id) => ['role_id' => $role->id, 'permission_id' => $id])->all());
                    }
                });
        }, 3);
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(PortalPermissions::CAPABILITIES))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
