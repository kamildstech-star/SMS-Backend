<?php

namespace App\Support;

use App\Models\AuditLog;

final class Audit
{
    public static function record(int $school, ?int $actor, string $action, string $type, int $subject, array $context = []): void
    {
        AuditLog::query()->create([
            'school_id' => $school, 'actor_id' => $actor, 'action' => $action,
            'subject_type' => $type, 'subject_id' => $subject,
            'request_id' => app()->runningInConsole() && ! app()->bound('request') ? null : request()->attributes->get('request_id'),
            'context' => $context ?: null,
        ]);
    }
}
