<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_expense_categories', function (Blueprint $table): void {
            $this->school($table, 'ops_category_school_id');
            $table->string('code', 32);
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->unique(['school_id', 'code'], 'ops_category_code');
        });

        Schema::create('ops_expense_entries', function (Blueprint $table): void {
            $this->school($table, 'ops_entry_school_id');
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('original_id')->nullable();
            $table->unsignedBigInteger('reversal_claim')->nullable();
            $table->string('kind', 12);
            $table->date('effective_on');
            $table->unsignedBigInteger('amount_paisa');
            $table->string('description', 240);
            $table->string('reference', 72);
            $table->string('reference_claim', 72)->nullable();
            $table->uuid('client_key');
            $table->char('request_hash', 64);
            $table->string('status', 12)->default('pending');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reason', 300)->nullable();
            $table->foreign(['school_id', 'category_id'], 'ops_entry_category_fk')->references(['school_id', 'id'])->on('ops_expense_categories')->restrictOnDelete();
            $table->foreign(['school_id', 'original_id'], 'ops_entry_original_fk')->references(['school_id', 'id'])->on('ops_expense_entries')->restrictOnDelete();
            $table->unique(['school_id', 'reference_claim'], 'ops_entry_reference_once');
            $table->unique(['school_id', 'reversal_claim'], 'ops_entry_reversal_once');
            $table->unique(['school_id', 'client_key'], 'ops_entry_replay');
            $table->index(['school_id', 'status', 'effective_on', 'category_id'], 'ops_entries_report');
        });

        Schema::create('ops_events', function (Blueprint $table): void {
            $this->school($table, 'ops_event_school_id');
            $table->string('title', 120);
            $table->string('location', 120)->nullable();
            $table->string('description', 600)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 12)->default('scheduled');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['school_id', 'starts_on', 'id'], 'ops_events_date');
        });

        Schema::create('ops_discipline_cases', function (Blueprint $table): void {
            $this->school($table, 'ops_case_school_id');
            $table->unsignedBigInteger('student_id');
            $table->date('occurred_on');
            $table->string('category', 80);
            $table->text('summary');
            $table->string('status', 12)->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreign(['school_id', 'student_id'], 'ops_case_student_fk')->references(['school_id', 'id'])->on('students')->restrictOnDelete();
            $table->index(['school_id', 'student_id', 'occurred_on', 'id'], 'ops_cases_student');
            $table->index(['school_id', 'status', 'occurred_on', 'id'], 'ops_cases_status');
        });

        Schema::create('ops_discipline_revisions', function (Blueprint $table): void {
            $this->school($table, 'ops_revision_school_id');
            $table->unsignedBigInteger('case_id');
            $table->unsignedInteger('version');
            $table->string('status', 12);
            $table->string('reason', 600);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreign(['school_id', 'case_id'], 'ops_revision_case_fk')->references(['school_id', 'id'])->on('ops_discipline_cases')->restrictOnDelete();
            $table->unique(['school_id', 'case_id', 'version'], 'ops_revision_once');
        });
    }

    public function down(): void
    {
        foreach (['ops_discipline_revisions', 'ops_discipline_cases', 'ops_events', 'ops_expense_entries', 'ops_expense_categories'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('School operations history exists. Restore an authorized backup rather than rolling back these tables.');
            }
        }
        foreach (['ops_discipline_revisions', 'ops_discipline_cases', 'ops_events', 'ops_expense_entries', 'ops_expense_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function school(Blueprint $table, string $index): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->timestamps();
        $table->unique(['school_id', 'id'], $index);
    }
};
