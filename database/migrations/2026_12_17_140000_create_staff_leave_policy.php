<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_leave_policies', function (Blueprint $table): void {
            $this->scoped($table);
            $this->reference($table, 'leave_type_id', 'hr_leave_types', 'leave_policy_type_scope');
            $this->reference($table, 'created_by', 'users', 'leave_policy_creator_scope');
            $table->unsignedInteger('version');
            $table->date('effective_on');
            $table->boolean('track_balance');
            $table->boolean('is_unpaid');
            $table->unsignedSmallInteger('base_divisor')->nullable();
            $table->unique(['school_id', 'leave_type_id', 'version'], 'leave_policy_version_once');
            $table->unique(['school_id', 'leave_type_id', 'effective_on'], 'leave_policy_date_once');
            $table->unique(['school_id', 'leave_type_id', 'id'], 'leave_policy_type_reference');
        });

        Schema::create('hr_leave_grants', function (Blueprint $table): void {
            $this->scoped($table);
            $this->reference($table, 'leave_type_id', 'hr_leave_types', 'leave_grant_type_scope');
            $this->reference($table, 'staff_id', 'staff', 'leave_grant_staff_scope');
            $table->unsignedSmallInteger('year');
            $table->unsignedSmallInteger('total_days');
            $table->unsignedInteger('version');
            $table->unique(['school_id', 'staff_id', 'leave_type_id', 'year'], 'leave_grant_period_once');
            $table->unique(['school_id', 'staff_id', 'leave_type_id', 'id'], 'leave_grant_staff_type_reference');
            $table->index(['school_id', 'year', 'id'], 'leave_grant_year_listing');
        });

        Schema::create('hr_leave_grant_revisions', function (Blueprint $table): void {
            $this->scoped($table);
            $this->reference($table, 'grant_id', 'hr_leave_grants', 'leave_grant_revision_grant');
            $this->reference($table, 'changed_by', 'users', 'leave_grant_revision_actor');
            $table->unsignedSmallInteger('total_days');
            $table->unsignedInteger('version');
            $table->unique(['school_id', 'grant_id', 'version'], 'leave_grant_revision_once');
        });

        // Deliberately additive: the migration never reclassifies an existing leave.
        Schema::create('hr_leave_policy_snapshots', function (Blueprint $table): void {
            $this->scoped($table);
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('staff_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->unsignedBigInteger('policy_id');
            $table->unsignedBigInteger('grant_id')->nullable();
            $table->foreign(['school_id', 'staff_id', 'request_id'], 'leave_snapshot_request_scope')
                ->references(['school_id', 'staff_id', 'id'])->on('hr_leave_requests')->restrictOnDelete();
            $table->foreign(['school_id', 'leave_type_id', 'policy_id'], 'leave_snapshot_policy_scope')
                ->references(['school_id', 'leave_type_id', 'id'])->on('hr_leave_policies')->restrictOnDelete();
            $table->foreign(['school_id', 'staff_id', 'leave_type_id', 'grant_id'], 'leave_snapshot_grant_scope')
                ->references(['school_id', 'staff_id', 'leave_type_id', 'id'])->on('hr_leave_grants')->restrictOnDelete();
            $table->unsignedSmallInteger('charge_days');
            $table->unique(['school_id', 'request_id'], 'leave_snapshot_request_once');
            $table->index(['school_id', 'grant_id'], 'leave_snapshot_grant_usage');
        });
    }

    public function down(): void
    {
        $tables = ['hr_leave_policy_snapshots', 'hr_leave_grant_revisions', 'hr_leave_grants', 'hr_leave_policies'];
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Leave policy history exists. Use reviewed restore or forward recovery.');
            }
        }
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function scoped(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unique(['school_id', 'id']);
        $table->timestamps();
    }

    private function reference(Blueprint $table, string $field, string $target, string $name): void
    {
        $table->unsignedBigInteger($field);
        $table->foreign(['school_id', $field], $name)
            ->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }
};
