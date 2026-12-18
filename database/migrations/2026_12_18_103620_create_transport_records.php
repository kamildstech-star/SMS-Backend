<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transport_vehicles', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('registration_no', 30);
            $t->string('name', 100);
            $t->unsignedSmallInteger('seats');
            $t->date('safety_valid_until')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unique(['school_id', 'registration_no'], 'tr_vehicle_registration');
        });
        Schema::create('transport_drivers', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('code', 30);
            $t->string('name', 100);
            $t->unsignedBigInteger('staff_id')->nullable();
            $this->link($t, 'staff_id', 'staff', 'tr_driver_staff');
            $t->date('license_valid_until');
            $t->boolean('is_active')->default(true);
            $t->unique(['school_id', 'code'], 'tr_driver_code');
            $t->unique(['school_id', 'staff_id'], 'tr_driver_staff_once');
        });
        Schema::create('transport_routes', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('code', 30);
            $t->string('name', 100);
            $t->enum('direction', ['inbound', 'outbound']);
            $t->boolean('is_active')->default(true);
            $t->unique(['school_id', 'code'], 'tr_route_code');
        });
        Schema::create('transport_stops', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('route_id');
            $this->link($t, 'route_id', 'transport_routes', 'tr_stop_route');
            $t->string('code', 30);
            $t->string('name', 100);
            $t->unsignedSmallInteger('position');
            $t->unique(['school_id', 'route_id', 'code'], 'tr_stop_code');
            $t->unique(['school_id', 'route_id', 'position'], 'tr_stop_position');
            $t->unique(['school_id', 'route_id', 'id'], 'tr_stop_scope');
        });
        Schema::create('transport_route_runs', function (Blueprint $t): void {
            $this->scoped($t);
            foreach (['route_id' => 'routes', 'vehicle_id' => 'vehicles', 'driver_id' => 'drivers'] as $key => $table) {
                $t->unsignedBigInteger($key);
                $this->link($t, $key, 'transport_'.$table, 'tr_run_'.$table);
            }
            $t->string('code', 30);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->time('starts_at');
            $t->time('ends_at');
            $t->unsignedSmallInteger('seat_capacity');
            $t->unsignedBigInteger('monthly_fee_paisa');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('closed_by')->nullable();
            $this->link($t, 'closed_by', 'users', 'tr_run_close_actor');
            $t->string('close_reason', 500)->nullable();
            $t->unique(['school_id', 'route_id', 'code', 'starts_on'], 'tr_run_code_start');
            $t->unique(['school_id', 'route_id', 'id'], 'tr_run_scope');
            $t->index(['school_id', 'vehicle_id', 'starts_on', 'ends_on'], 'tr_run_vehicle_range');
            $t->index(['school_id', 'driver_id', 'starts_on', 'ends_on'], 'tr_run_driver_range');
        });
        Schema::create('student_transport_assignments', function (Blueprint $t): void {
            $this->scoped($t);
            foreach (['student_id', 'year_id', 'enrollment_id', 'route_id', 'run_id', 'pickup_stop_id', 'dropoff_stop_id'] as $key) {
                $t->unsignedBigInteger($key);
            }
            $t->foreign(['school_id', 'student_id', 'year_id', 'enrollment_id'], 'tr_seat_enrollment')
                ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
            foreach (['run_id' => 'transport_route_runs', 'pickup_stop_id' => 'transport_stops', 'dropoff_stop_id' => 'transport_stops'] as $key => $target) {
                $t->foreign(['school_id', 'route_id', $key], 'tr_seat_'.$key)
                    ->references(['school_id', 'route_id', 'id'])->on($target)->restrictOnDelete();
            }
            $t->enum('direction', ['inbound', 'outbound']);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->unsignedBigInteger('monthly_fee_paisa');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->string('close_reason', 500)->nullable();
            $this->link($t, 'created_by', 'users', 'tr_seat_actor');
            $this->link($t, 'closed_by', 'users', 'tr_seat_close_actor');
            $t->date('effective_starts_on')->nullable()->storedAs('CASE WHEN ends_on > starts_on THEN starts_on ELSE NULL END');
            $t->unique(['school_id', 'student_id', 'direction', 'effective_starts_on'], 'tr_seat_once');
            $t->index(['school_id', 'run_id', 'starts_on', 'ends_on'], 'tr_seat_run_range');
            $t->index(['school_id', 'enrollment_id', 'starts_on', 'ends_on'], 'tr_seat_enroll_range');
        });
    }

    public function down(): void
    {
        foreach (['student_transport_assignments', 'transport_route_runs', 'transport_stops', 'transport_routes', 'transport_drivers', 'transport_vehicles'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function scoped(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->timestamps();
        $t->unique(['school_id', 'id']);
    }

    private function link(Blueprint $t, string $column, string $target, string $key): void
    {
        $t->foreign(['school_id', $column], $key)->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }
};
