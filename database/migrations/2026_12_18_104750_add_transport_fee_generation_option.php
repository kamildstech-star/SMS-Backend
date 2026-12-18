<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_periods', function (Blueprint $table): void {
            $table->unsignedBigInteger('transport_fee_head_id')->nullable();
            $table->foreign(['school_id', 'transport_fee_head_id'], 'fee_period_transport_head_fk')
                ->references(['school_id', 'id'])->on('fee_heads')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('fee_periods')->whereNotNull('transport_fee_head_id')->exists()) {
            throw new RuntimeException('Restore a verified backup rather than removing posted transport billing evidence.');
        }
        Schema::table('fee_periods', function (Blueprint $table): void {
            $table->dropForeign('fee_period_transport_head_fk');
            $table->dropColumn('transport_fee_head_id');
        });
    }
};
