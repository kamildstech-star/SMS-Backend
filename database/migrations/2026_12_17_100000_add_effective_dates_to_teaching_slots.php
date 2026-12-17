<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teaching_slots', function (Blueprint $table): void {
            // Null means the original academic-year boundary for legacy templates.
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('teaching_slots')->whereNotNull('effective_from')->orWhereNotNull('effective_until')->exists()) {
            throw new LogicException('Timetable date ranges are in use. Preserve them with a forward fix or a reviewed backup restore.');
        }

        Schema::table('teaching_slots', function (Blueprint $table): void {
            $table->dropColumn(['effective_from', 'effective_until']);
        });
    }
};
