<?php

namespace App\Domain\Access;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class Sessions
{
    public const EPOCH_KEY = 'sms_session_epoch';

    /** Caller must persist the user, holding its school write lock. */
    public static function invalidate(User $user): void
    {
        $user->forceFill(['session_epoch' => $user->session_epoch + 1, 'remember_token' => null]);
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)->delete();
        }
    }

    public static function clearResetTokens(string ...$emails): void
    {
        DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
    }
}
