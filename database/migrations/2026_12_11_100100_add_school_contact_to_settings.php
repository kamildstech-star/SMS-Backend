<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_settings', function (Blueprint $table): void {
            $table->string('office_email', 254)->nullable();
            $table->string('office_phone', 32)->nullable();
            $table->string('office_address', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('school_settings', function (Blueprint $table): void {
            $table->dropColumn(['office_email', 'office_phone', 'office_address']);
        });
    }
};
