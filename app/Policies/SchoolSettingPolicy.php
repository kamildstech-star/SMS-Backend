<?php

namespace App\Policies;

use App\Models\SchoolSetting;
use App\Models\User;

final class SchoolSettingPolicy
{
    public function view(User $actor, SchoolSetting $settings): bool
    {
        return $actor->school_id === $settings->school_id && $actor->allows('settings.view');
    }

    public function update(User $actor, SchoolSetting $settings): bool
    {
        return $actor->school_id === $settings->school_id && $actor->allows('settings.update');
    }
}
