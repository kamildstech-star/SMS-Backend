<?php

namespace App\Providers;

use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Policies\SchoolSettingPolicy;
use App\Policies\UserPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(SchoolSetting::class, SchoolSettingPolicy::class);
        RateLimiter::for('sms-login', function (Request $request) {
            $email = $this->limiterIdentity($request);

            return [
                Limit::perMinute(20)->by('login-ip:'.$request->ip()),
                Limit::perMinute(5)->by('login-account:'.$request->ip().':'.$email),
            ];
        });
        RateLimiter::for('sms-recovery', fn (Request $request) => [
            Limit::perMinute(10)->by('recovery-ip:'.$request->ip()),
            Limit::perMinutes(15, 5)->by('recovery-account:'.$request->ip().':'.$this->limiterIdentity($request)),
        ]);
        RateLimiter::for('sms-api', fn (Request $request) => Limit::perMinute(120)->by('sms-api:'.($request->user()?->id ?? $request->ip())));
        ResetPassword::createUrlUsing(static fn (User $user, string $token) => rtrim((string) config('sms.frontend_url'), '/')
            .'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email], '', '&', PHP_QUERY_RFC3986));
    }

    private function limiterIdentity(Request $request): string
    {
        $email = $request->input('email');

        return hash('sha256', is_string($email) ? mb_strtolower(trim(substr($email, 0, 256))) : '');
    }
}
