<?php

use App\Domain\HumanResources\PhaseNinePermissions;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (PhaseNinePermissions::CAPABILITIES as $name => $label) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
            }
            $permissions = DB::table('permissions')->whereIn('name', array_keys(PhaseNinePermissions::CAPABILITIES))->pluck('id');
            DB::table('roles')->where('is_system', true)->where('slug', Role::ADMINISTRATOR)
                ->chunkById(100, function ($roles) use ($permissions): void {
                    foreach ($roles as $role) {
                        DB::table('permission_role')->insertOrIgnore($permissions
                            ->map(fn ($id) => ['role_id' => $role->id, 'permission_id' => $id])->all());
                    }
                });
        }, 3);
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(PhaseNinePermissions::CAPABILITIES))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
