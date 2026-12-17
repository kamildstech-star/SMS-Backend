<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_identities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('guardian_id')->nullable();
            $table->unsignedBigInteger('verified_by');
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->string('kind', 10);
            $table->char('email_fingerprint', 64);
            $table->timestamp('verified_at');
            $table->timestamp('revoked_at')->nullable();
            $table->text('verified_reason');
            $table->text('revoked_reason')->nullable();
            // A nullable unique marker preserves revoked rows while allowing later verification.
            $table->unsignedTinyInteger('active_marker')->nullable()->storedAs('case when revoked_at is null then 1 else null end');
            $table->timestamps();
            $table->unique(['school_id', 'id'], 'portal_id_school_unique');
            $table->unique(['school_id', 'user_id', 'active_marker'], 'portal_id_one_account');
            $table->unique(['school_id', 'student_id', 'active_marker'], 'portal_id_one_student');
            $table->unique(['school_id', 'guardian_id', 'active_marker'], 'portal_id_one_guardian');
            foreach (['user_id' => 'users', 'student_id' => 'students', 'guardian_id' => 'guardians', 'verified_by' => 'users', 'revoked_by' => 'users'] as $column => $target) {
                $table->foreign(['school_id', $column], 'portal_id_'.$column.'_scope')
                    ->references(['school_id', 'id'])->on($target)->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (DB::table('portal_identities')->exists()) {
            throw new LogicException('Verified account-link history exists. Preserve it with a forward migration or a reviewed restore.');
        }

        Schema::dropIfExists('portal_identities');
    }
};
