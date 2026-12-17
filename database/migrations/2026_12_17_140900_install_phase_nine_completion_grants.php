<?php

use App\Domain\HumanResources\PhaseNinePermissions;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const EXTENSIONS = ['hr.leave.policy', 'payroll.ledger.view', 'payroll.advance.record',
        'payroll.adjustment.request', 'payroll.adjustment.approve'];

    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (self::EXTENSIONS as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => PhaseNinePermissions::CAPABILITIES[$name]]);
            }
            $permissions = DB::table('permissions')->whereIn('name', self::EXTENSIONS)->pluck('id');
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
        $ids = DB::table('permissions')->whereIn('name', self::EXTENSIONS)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
