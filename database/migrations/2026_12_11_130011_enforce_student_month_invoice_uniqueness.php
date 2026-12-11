<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('fee_invoices')->select('school_id', 'student_id', 'month')
            ->groupBy('school_id', 'student_id', 'month')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException(
                'Existing student/month fee invoices overlap across years. Retain all ledger records and reconcile the legacy duplicates before applying this constraint.',
            );
        }

        Schema::table('fee_invoices', function (Blueprint $table): void {
            $table->unique(['school_id', 'student_id', 'month'], 'fee_invoice_student_month_once');
        });
    }

    public function down(): void
    {
        Schema::table('fee_invoices', function (Blueprint $table): void {
            $table->dropUnique('fee_invoice_student_month_once');
        });
    }
};
