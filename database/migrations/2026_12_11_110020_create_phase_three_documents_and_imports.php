<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table): void {
            $table->unique(['school_id', 'id'], 'attachment_school_id_pair');
        });

        foreach ([
            'student_documents' => ['student_id', 'students'],
            'admission_documents' => ['application_id', 'admission_applications'],
        ] as $name => [$parentKey, $parentTable]) {
            Schema::create($name, function (Blueprint $table) use ($parentKey, $parentTable, $name): void {
                $table->id();
                $table->foreignId('school_id')->constrained()->restrictOnDelete();
                $table->unsignedBigInteger($parentKey);
                $table->unsignedBigInteger('attachment_id');
                $table->string('kind', 32);
                $table->timestamps();

                $table->foreign(['school_id', $parentKey], $name.'_owner_fk')
                    ->references(['school_id', 'id'])->on($parentTable)->restrictOnDelete();
                $table->foreign(['school_id', 'attachment_id'], $name.'_attachment_fk')
                    ->references(['school_id', 'id'])->on('attachments')->restrictOnDelete();
                $table->unique(['school_id', $parentKey, 'attachment_id'], $name.'_unique_attachment');
                $table->index(['school_id', $parentKey, 'id'], $name.'_owner_index');
            });
        }

        Schema::create('student_import_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('requested_by');
            $table->uuid('request_key');
            $table->char('source_sha256', 64);
            $table->unsignedSmallInteger('row_count');
            $table->timestamps();

            $table->foreign(['school_id', 'requested_by'], 'student_import_school_actor_fk')
                ->references(['school_id', 'id'])->on('users')->restrictOnDelete();
            $table->unique(['school_id', 'id'], 'student_import_school_id_pair');
            $table->unique(['school_id', 'requested_by', 'request_key'], 'student_import_request_unique');
        });

        Schema::create('student_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedSmallInteger('source_row');
            $table->unsignedBigInteger('student_id');
            $table->timestamps();

            $table->foreign(['school_id', 'batch_id'], 'student_import_rows_school_batch_fk')
                ->references(['school_id', 'id'])->on('student_import_batches')->restrictOnDelete();
            $table->foreign(['school_id', 'student_id'], 'student_import_rows_school_student_fk')
                ->references(['school_id', 'id'])->on('students')->restrictOnDelete();
            $table->unique(['school_id', 'batch_id', 'source_row'], 'student_import_rows_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_import_rows');
        Schema::dropIfExists('student_import_batches');
        Schema::dropIfExists('admission_documents');
        Schema::dropIfExists('student_documents');
        Schema::table('attachments', function (Blueprint $table): void {
            $table->dropUnique('attachment_school_id_pair');
        });
    }
};
