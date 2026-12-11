<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 160);
            $table->timestamps();
        });
        Schema::create('school_settings', function (Blueprint $table) {
            $table->foreignId('school_id')->primary()->constrained()->restrictOnDelete();
            $table->string('timezone', 64)->default('Asia/Karachi');
            $table->char('currency', 3)->default('PKR');
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 140);
            $table->string('email', 254)->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('session_epoch')->default(1);
            $table->rememberToken();
            $table->timestamps();
            $table->index(['school_id', 'is_active']);
        });
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email', 254)->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('slug', 80);
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->unique(['school_id', 'name']);
            $table->unique(['school_id', 'slug']);
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('label', 120);
        });
        Schema::create('role_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'role_id']);
        });
        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->restrictOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->uuid('request_id')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at');
            $table->index(['school_id', 'created_at', 'id']);
            $table->index(['school_id', 'subject_type', 'subject_id']);
        });
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 80)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('disk', 40);
            $table->string('storage_key', 191);
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();
            $table->unique(['disk', 'storage_key']);
            $table->index(['school_id', 'subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['attachments', 'audit_logs', 'permission_role', 'role_user', 'permissions', 'roles',
            'sessions', 'password_reset_tokens', 'users', 'school_settings', 'schools'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
