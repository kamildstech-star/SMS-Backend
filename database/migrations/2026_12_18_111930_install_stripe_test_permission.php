<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('permissions')->insertOrIgnore(['name' => 'stripe.testing.view', 'label' => 'View Stripe sandbox reconciliation']);
            $id = DB::table('permissions')->where('name', 'stripe.testing.view')->value('id');
            DB::table('roles')->where('is_system', true)->where('slug', Role::ADMINISTRATOR)->chunkById(100, function ($roles) use ($id): void {
                DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => ['role_id' => $role->id, 'permission_id' => $id])->all());
            });
        }, 3);
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', 'stripe.testing.view')->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
