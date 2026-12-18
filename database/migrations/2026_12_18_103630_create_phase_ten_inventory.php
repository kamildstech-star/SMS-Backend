<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_vendors', function (Blueprint $t): void {
            self::scoped($t);
            $t->string('code', 40);
            $t->string('name', 160);
            $t->string('email', 254)->nullable();
            $t->string('phone', 32)->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->unique(['school_id', 'code'], 'inv_vendor_code');
        });

        Schema::create('inventory_items', function (Blueprint $t): void {
            self::scoped($t);
            $t->string('code', 40);
            $t->string('name', 160);
            $t->string('unit', 24);
            $t->unsignedInteger('reorder_level')->default(0);
            self::vendor($t, 'inv_item_vendor');
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->unique(['school_id', 'code'], 'inv_item_code');
        });

        Schema::create('inventory_stock_movements', function (Blueprint $t): void {
            self::scoped($t);
            $t->unsignedBigInteger('item_id');
            $t->unsignedBigInteger('reversal_of_id')->nullable();
            $t->string('kind', 10);
            $t->integer('delta');
            $t->date('recorded_on');
            $t->string('reason', 500);
            $t->uuid('request_key');
            $t->char('fingerprint', 64);
            self::vendor($t, 'inv_move_vendor');
            self::actor($t, 'inv_move_actor');
            $t->unique(['school_id', 'item_id', 'id'], 'inv_move_item_scope');
            $t->unique(['school_id', 'request_key'], 'inv_move_request');
            $t->unique(['school_id', 'reversal_of_id'], 'inv_move_reverse_once');
            $t->foreign(['school_id', 'item_id'], 'inv_move_item_fk')
                ->references(['school_id', 'id'])->on('inventory_items')->restrictOnDelete();
            $t->foreign(['school_id', 'item_id', 'reversal_of_id'], 'inv_move_reverse_fk')
                ->references(['school_id', 'item_id', 'id'])->on('inventory_stock_movements')->restrictOnDelete();
        });

        Schema::create('inventory_assets', function (Blueprint $t): void {
            self::scoped($t);
            $t->string('code', 40);
            $t->string('name', 160);
            $t->string('serial_number', 100)->nullable();
            self::vendor($t, 'inv_asset_vendor');
            $t->string('status', 16)->default('available');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->unique(['school_id', 'code'], 'inv_asset_code');
            $t->foreign(['school_id', 'staff_id'], 'inv_asset_staff')
                ->references(['school_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::create('inventory_asset_history', function (Blueprint $t): void {
            self::scoped($t);
            $t->unsignedBigInteger('asset_id');
            $t->string('action', 20);
            $t->string('from_status', 16)->nullable();
            $t->string('to_status', 16);
            $t->unsignedBigInteger('from_staff_id')->nullable();
            $t->unsignedBigInteger('to_staff_id')->nullable();
            $t->string('reason', 500)->nullable();
            $t->date('recorded_on');
            $t->unsignedInteger('asset_version');
            $t->uuid('request_key')->nullable();
            $t->char('fingerprint', 64)->nullable();
            self::actor($t, 'inv_asset_event_actor');
            $t->unique(['school_id', 'asset_id', 'asset_version'], 'inv_asset_event_version');
            $t->unique(['school_id', 'request_key'], 'inv_asset_request');
            $t->foreign(['school_id', 'asset_id'], 'inv_asset_event_asset')
                ->references(['school_id', 'id'])->on('inventory_assets')->restrictOnDelete();
            foreach (['from_staff_id', 'to_staff_id'] as $field) {
                $t->foreign(['school_id', $field], 'inv_asset_event_'.$field)
                    ->references(['school_id', 'id'])->on('staff')->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        foreach (['inventory_stock_movements', 'inventory_asset_history', 'inventory_assets', 'inventory_items', 'inventory_vendors'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Restore the verified backup instead of removing inventory records.');
            }
        }
        foreach (['inventory_stock_movements', 'inventory_asset_history', 'inventory_assets', 'inventory_items', 'inventory_vendors'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private static function scoped(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->timestamps();
        $t->unique(['school_id', 'id']);
    }

    private static function vendor(Blueprint $t, string $key): void
    {
        $t->unsignedBigInteger('vendor_id')->nullable();
        $t->foreign(['school_id', 'vendor_id'], $key)->references(['school_id', 'id'])->on('inventory_vendors')->restrictOnDelete();
    }

    private static function actor(Blueprint $t, string $key): void
    {
        $t->unsignedBigInteger('actor_id');
        $t->foreign(['school_id', 'actor_id'], $key)->references(['school_id', 'id'])->on('users')->restrictOnDelete();
    }
};
