<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_expense_entries', function (Blueprint $table): void {
            // Existing expenses and reversals stay unclassified; do not infer how a past payment happened.
            $table->enum('payment_method', ['cash', 'bank_transfer', 'cheque', 'card'])->nullable();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->string('vendor_code', 40)->nullable();
            $table->string('vendor_name', 160)->nullable();
            $table->foreign(['school_id', 'vendor_id'], 'ops_entry_vendor_scope')
                ->references(['school_id', 'id'])->on('inventory_vendors')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('ops_expense_entries')->where(fn ($q) => $q->whereNotNull('payment_method')
            ->orWhereNotNull('vendor_id')->orWhereNotNull('vendor_code')->orWhereNotNull('vendor_name'))->exists()) {
            throw new RuntimeException('Expense evidence classification exists. Restore a verified backup instead of removing it.');
        }
        Schema::table('ops_expense_entries', function (Blueprint $table): void {
            $table->dropForeign('ops_entry_vendor_scope');
        });
        Schema::table('ops_expense_entries', function (Blueprint $table): void {
            $table->dropColumn(['payment_method', 'vendor_id', 'vendor_code', 'vendor_name']);
        });
    }
};
