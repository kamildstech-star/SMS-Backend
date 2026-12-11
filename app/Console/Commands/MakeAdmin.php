<?php

namespace App\Console\Commands;

use App\Domain\Access\AccessCatalog;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use App\Support\Passwords;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class MakeAdmin extends Command
{
    protected $signature = 'sms:make-admin';

    protected $description = 'Create an initial School Admin with a hidden interactive password prompt';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command interactively; credentials cannot be supplied by arguments.');

            return self::FAILURE;
        }
        $school = School::query()->where('code', AccessCatalog::SCHOOL_CODE)->first();
        if (! $school) {
            $this->error('Run php artisan migrate --seed first.');

            return self::FAILURE;
        }
        if ($this->hasAdmin($school)) {
            $this->error('A School Admin already exists. Use the account administration or recovery process.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Name'));
        $email = mb_strtolower(trim((string) $this->ask('Email')));
        $validator = Validator::make(['name' => $name, 'email' => $email], [
            'name' => ['required', 'max:140'], 'email' => ['required', 'email:rfc', 'max:254'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }
        $password = (string) $this->secret('Password (at least 12 characters)');
        $confirm = (string) $this->secret('Repeat password');
        if (! Passwords::acceptable($password) || $password !== $confirm) {
            $this->error('Choose a matching password of at least 12 characters and at most 72 bytes.');

            return self::FAILURE;
        }

        $created = DB::transaction(function () use ($school, $name, $email, $password) {
            $school = School::query()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            if ($this->hasAdmin($school) || User::query()->where('email', $email)->exists()) {
                return false;
            }
            $role = $school->roles()->where('slug', Role::ADMINISTRATOR)->where('is_system', true)->firstOrFail();
            $user = $school->users()->create(['name' => $name, 'email' => $email, 'password' => $password, 'is_active' => true]);
            $user->roles()->attach($role);
            Audit::record($school->id, null, 'admin.provisioned', 'user', $user->id);

            return true;
        }, 3);
        if (! $created) {
            $this->error('A School Admin or user with this email already exists.');

            return self::FAILURE;
        }

        $this->info('School Admin created.');

        return self::SUCCESS;
    }

    private function hasAdmin(School $school): bool
    {
        return $school->users()->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.slug', Role::ADMINISTRATOR)->where('roles.is_system', true))
            ->exists();
    }
}
