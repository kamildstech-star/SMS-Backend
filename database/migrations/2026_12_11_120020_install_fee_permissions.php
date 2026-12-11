<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        'fees.view' => 'View fees, invoices, and school finance reports',
        'fees.configure' => 'Configure fee plans, assignments, and concessions',
        'fees.generate' => 'Issue monthly invoices and late charges',
        'fees.collect' => 'Record payments and operate an own cashier shift',
        'fees.bank.record' => 'Record externally verified bank payments',
        'fees.adjust' => 'Post signed invoice adjustments',
        'fees.reverse' => 'Correct a posted payment by reversal',
        'fees.refunds.request' => 'Request refunds',
        'fees.refunds.approve' => 'Approve or reject refund requests',
        'fees.refunds.settle' => 'Record independently confirmed refund settlement',
        'fees.reconcile' => 'Reconcile another cashier shift and view all shifts',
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
