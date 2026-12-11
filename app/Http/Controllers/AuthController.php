<?php

namespace App\Http\Controllers;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Http\Requests\CredentialsRequest;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class AuthController
{
    public function login(CredentialsRequest $request)
    {
        $input = $request->validated();
        $guard = Auth::guard('web');
        $school = School::query()->where('code', AccessCatalog::SCHOOL_CODE)->value('id');
        $user = null;
        if ($school !== null && strlen($input['password']) <= 72 && ! str_contains($input['password'], "\0")) {
            $user = DB::transaction(function () use ($guard, $input, $school) {
                // Normally failed attempts hold no school lock. For valid credentials, keep
                // Laravel's optional password rehash in the same lock as credential changes.
                $current = static function (User $candidate) use ($school): bool {
                    $lockedSchool = School::query()->whereKey($school)->lockForUpdate()->first();
                    $latest = $lockedSchool?->users()->whereKey($candidate->id)->lockForUpdate()->first();

                    return $latest !== null && $latest->is_active
                        && $latest->session_epoch === $candidate->session_epoch
                        && $latest->email === $candidate->email
                        && hash_equals($latest->getAuthPassword(), $candidate->getAuthPassword());
                };
                if (! $guard->attemptWhen([...$input, 'is_active' => true, 'school_id' => $school], $current, false)) {
                    return null;
                }

                $user = $guard->user();
                Audit::record($user->school_id, $user->id, 'auth.signed_in', 'user', $user->id);

                return $user;
            });
        }
        if ($user === null) {
            throw ValidationException::withMessages(['email' => 'These sign-in details are not valid.']);
        }

        $request->session()->regenerate();
        $request->session()->put(Sessions::EPOCH_KEY, $user->session_epoch);

        return response()->noContent();
    }

    public function logout(Request $request)
    {
        $user = $request->user('web');
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($user instanceof User) {
            Audit::record($user->school_id, $user->id, 'auth.signed_out', 'user', $user->id);
        }

        return response()->noContent();
    }

    public function forgot(CredentialsRequest $request)
    {
        $email = $request->validated('email');
        $notice = DB::transaction(function () use ($email) {
            $school = School::query()->where('code', AccessCatalog::SCHOOL_CODE)->lockForUpdate()->first();
            if (! $school) {
                return null;
            }

            // Generate under the same guard as changes to credentials. Deliver after commit.
            $notice = null;
            Password::sendResetLink(['email' => $email, 'is_active' => true, 'school_id' => $school->id], static function (User $user, string $token) use (&$notice) {
                $notice = [$user, $token];
            });

            return $notice;
        }, 3);
        if ($notice !== null) {
            try {
                $notice[0]->sendPasswordResetNotification($notice[1]);
            } catch (TransportExceptionInterface) {
                Log::warning('Password reset delivery unavailable.', ['request_id' => $request->attributes->get('request_id')]);
            }
        }

        // Same public response for absent, inactive, throttled-by-broker, and active accounts.
        return response()->noContent();
    }

    public function reset(CredentialsRequest $request)
    {
        $data = $request->validated();
        $status = DB::transaction(function () use ($data) {
            $school = School::query()->where('code', AccessCatalog::SCHOOL_CODE)->lockForUpdate()->first();
            if (! $school) {
                return Password::INVALID_TOKEN;
            }

            return Password::reset([...$data, 'is_active' => true, 'school_id' => $school->id], function (User $user, string $password) use ($school) {
                Sessions::invalidate($user);
                $user->forceFill(['password' => $password])->save();
                Audit::record($school->id, $user->id, 'auth.password_reset', 'user', $user->id);
                event(new PasswordReset($user));
            });
        }, 3);
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => 'The reset link is invalid or expired. Request a new link.']);
        }

        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
