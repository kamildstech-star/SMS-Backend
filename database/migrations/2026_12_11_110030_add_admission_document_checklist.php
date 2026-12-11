<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_applications', function (Blueprint $table): void {
            $table->json('required_document_kinds')->nullable();
            $table->index(['school_id', 'year_id', 'date_of_birth', 'status'], 'admission_pending_identity_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('admission_applications', function (Blueprint $table): void {
            $table->dropIndex('admission_pending_identity_lookup');
            $table->dropColumn('required_document_kinds');
        });
    }
};
