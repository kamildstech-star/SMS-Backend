<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_books', function (Blueprint $table): void {
            $this->school($table);
            $table->string('title', 200);
            $table->string('author', 160);
            $table->string('isbn', 32)->nullable();
            $table->string('category', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->index(['school_id', 'title']);
        });

        Schema::create('library_copies', function (Blueprint $table): void {
            $this->school($table);
            $table->unsignedBigInteger('book_id');
            $table->string('accession', 40);
            $table->string('shelf', 80)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreign(['school_id', 'book_id'], 'library_book_school_fk')
                ->references(['school_id', 'id'])->on('library_books')->restrictOnDelete();
            $table->unique(['school_id', 'accession'], 'library_accession_unique');
        });

        Schema::create('library_policies', function (Blueprint $table): void {
            $this->school($table);
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('loan_days');
            $table->unsignedInteger('daily_fine_paisa');
            $table->unsignedInteger('fine_cap_paisa');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->unique(['school_id', 'version'], 'library_policy_version_unique');
        });

        Schema::create('library_loans', function (Blueprint $table): void {
            $this->school($table);
            $table->unsignedBigInteger('copy_id');
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->unsignedBigInteger('policy_id');
            $table->string('book_title', 200);
            $table->string('copy_accession', 40);
            $table->string('borrower_name', 200);
            $table->string('borrower_reference', 80);
            $table->uuid('client_key');
            $table->date('issued_on');
            $table->date('due_on');
            $table->date('returned_on')->nullable();
            $table->unsignedBigInteger('open_copy_id')->nullable()->storedAs('CASE WHEN returned_on IS NULL THEN copy_id ELSE NULL END');
            $table->unsignedInteger('late_days')->nullable();
            $table->unsignedInteger('assessed_fine_paisa')->nullable();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('returned_by')->nullable()->constrained('users')->restrictOnDelete();

            foreach (['copy_id' => 'library_copies',
                'student_id' => 'students', 'staff_id' => 'staff', 'policy_id' => 'library_policies'] as $field => $tableName) {
                $table->foreign(['school_id', $field], "library_loan_{$field}_fk")
                    ->references(['school_id', 'id'])->on($tableName)->restrictOnDelete();
            }
            $table->unique(['school_id', 'open_copy_id'], 'library_one_open_copy');
            $table->unique(['school_id', 'client_key'], 'library_issue_key_unique');
            $table->index(['school_id', 'returned_on', 'due_on'], 'library_overdue_index');
        });
    }

    public function down(): void
    {
        foreach (['library_loans', 'library_policies', 'library_copies', 'library_books'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function school(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->timestamps();
        $table->unique(['school_id', 'id'], $table->getTable().'_school_id_unique');
    }
};
