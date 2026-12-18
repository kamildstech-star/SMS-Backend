<?php

namespace App\Domain\Portal;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PortalNotifications
{
    private const TYPE = 'announcement.published';

    private const CHANNELS = ['email' => 'disabled', 'sms' => 'disabled', 'messaging' => 'disabled'];

    public function __construct(private readonly AccessAdministration $writes, private readonly PortalCommunication $communication) {}

    /** Called inside the announcement publication transaction. No recipient or contact data enters the queue. */
    public static function event(int $schoolId, string $type, int $subjectId): void
    {
        abort_unless($type === self::TYPE, 422, 'Notification event is not supported.');
        $template = self::template($schoolId);
        DB::table('portal_notification_events')->insertOrIgnore([
            'school_id' => $schoolId, 'type' => $type, 'subject_id' => $subjectId,
            'heading_template' => $template['heading'], 'body_template' => $template['body'],
            'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function requireReader(User $user): void
    {
        if (! PortalAccess::hasFamilyRole($user)
            && ($user->allows(PortalPermissions::ANNOUNCEMENTS) || $user->allows(PortalPermissions::COMMUNICATE))) {
            return;
        }
        abort_if(PortalAccess::children($user) === [], 403, 'A verified school portal account is required.');
    }

    public function preferences(User $user): array
    {
        $this->requireReader($user);
        $inApp = StudentData::scoped('portal_notification_preferences', $user->school_id)->where('user_id', $user->id)->value('in_app');

        return ['in_app' => $inApp === null || (bool) $inApp, 'channels' => self::CHANNELS];
    }

    public function updatePreferences(User $user, array $input): array
    {
        $this->requireReader($user);
        $d = StudentData::validate($input, ['in_app' => ['required', 'boolean']]);

        return $this->writes->write($user, function (School $school, User $current) use ($d) {
            $this->requireReader($current);
            DB::table('portal_notification_preferences')->upsert([[
                'school_id' => $school->id, 'user_id' => $current->id, 'in_app' => (bool) $d['in_app'],
                'created_at' => now(), 'updated_at' => now(),
            ]], ['school_id', 'user_id'], ['in_app', 'updated_at']);
            Audit::record($school->id, $current->id, 'portal.notification.preferences', 'user', $current->id, ['in_app' => (bool) $d['in_app']]);

            return $this->preferences($current);
        });
    }

    public function feed(User $user, ?int $id = null): array
    {
        if (! $this->preferences($user)['in_app']) {
            return [];
        }
        $visible = collect($this->communication->announcements($user))->keyBy('id');
        $children = collect(PortalAccess::hasFamilyRole($user) ? PortalAccess::children($user) : [])->keyBy('id');
        $rows = StudentData::scoped('portal_notification_events', $user->school_id)->where('status', 'ready')
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('type', self::TYPE)->whereNull('student_id')
                ->whereIn('subject_id', $visible->keys()))
                ->orWhere(fn ($a) => $a->where('type', '<>', self::TYPE)->whereIn('student_id', $children->keys())))
            ->when($id !== null, fn ($q) => $q->where('id', $id))
            ->lazyByIdDesc(100)->filter(fn ($row) => $row->type === self::TYPE || PortalAlertSources::visible($row))
            ->take(100)->collect();
        $reads = StudentData::scoped('portal_notification_reads', $user->school_id)->where('user_id', $user->id)
            ->whereIn('event_id', $rows->pluck('id'))->pluck('created_at', 'event_id');

        return $rows->map(function ($r) use ($visible, $children, $reads) {
            $a = $visible->get($r->subject_id);
            if ($r->type === self::TYPE) {
                $tokens = ['{{title}}' => $a['title'], '{{body}}' => $a['body']];
                $title = strtr($r->heading_template, $tokens);
                $body = strtr($r->body_template, $tokens);
                $published = $a['published_at'];
            } else {
                $title = $r->heading_template;
                $body = $children[$r->student_id]['name'].': '.$r->body_template;
                $published = $r->completed_at;
            }

            return ['id' => (int) $r->id, 'title' => $title, 'body' => $body,
                'published_at' => $published, 'read_at' => $reads[$r->id] ?? null];
        })->values()->all();
    }

    public function read(User $user, int $id): array
    {
        $this->requireReader($user);

        return $this->writes->write($user, function (School $school, User $current) use ($id) {
            abort_if($this->feed($current, $id) === [], 404, 'Notification not found.');
            DB::table('portal_notification_reads')->insertOrIgnore([
                'school_id' => $school->id, 'user_id' => $current->id, 'event_id' => $id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->feed($current, $id)[0];
        });
    }

    public function templates(User $user): array
    {
        abort_unless(! PortalAccess::hasFamilyRole($user) && $user->allows(PortalPermissions::COMMUNICATE), 403);

        return [self::template((int) $user->school_id)];
    }

    public function saveTemplate(User $user, array $input): array
    {
        abort_unless(! PortalAccess::hasFamilyRole($user) && $user->allows(PortalPermissions::COMMUNICATE), 403);
        $d = StudentData::validate($input, ['heading' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:800']]);
        $tokens = ['{{title}}' => '', '{{body}}' => ''];
        foreach ($d as $field => $template) {
            StudentData::require(! preg_match('/[{}]/', strtr($template, $tokens)), $field,
                'Only {{title}} and {{body}} placeholders are supported.');
        }

        return $this->writes->write($user, function (School $school, User $current) use ($d) {
            abort_unless(! PortalAccess::hasFamilyRole($current) && $current->allows(PortalPermissions::COMMUNICATE), 403);
            DB::table('portal_notification_templates')->upsert([[
                'school_id' => $school->id, 'type' => self::TYPE, 'heading' => $d['heading'], 'body' => $d['body'],
                'created_at' => now(), 'updated_at' => now(),
            ]], ['school_id', 'type'], ['heading', 'body', 'updated_at']);
            Audit::record($school->id, $current->id, 'portal.notification.template_updated', 'school', $school->id, ['type' => self::TYPE]);

            return self::template($school->id);
        });
    }

    public function events(User $user): array
    {
        abort_unless(! PortalAccess::hasFamilyRole($user) && $user->allows(PortalPermissions::COMMUNICATE), 403);
        $columns = ['id', 'type', 'status', 'attempts', 'last_failure_code', 'available_at', 'completed_at'];
        $events = StudentData::scoped('portal_notification_events', $user->school_id)->orderByDesc('id')->limit(100)->get($columns);
        $history = StudentData::scoped('portal_notification_attempts', $user->school_id)->whereIn('event_id', $events->pluck('id'))
            ->orderBy('sequence')->get(['event_id', 'sequence', 'status', 'failure_code', 'created_at'])->groupBy('event_id');

        return $events->map(fn ($event) => StudentData::fields($event, $columns) + [
            'history' => ($history[$event->id] ?? collect())->values()->all(),
        ])->all();
    }

    /** Internal publication only. Attempts are recorded without payload or PII, and never contact a provider. */
    public function publishInApp(int $limit): int
    {
        $limit = max(1, min(500, $limit));
        PortalAlertSources::discover($limit);
        $ready = 0;
        $ids = DB::table('portal_notification_events')->where('status', 'pending')->where('available_at', '<=', now())
            ->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            try {
                $ready += DB::transaction(function () use ($id): int {
                    $row = DB::table('portal_notification_events')->where('id', $id)->lockForUpdate()->first();
                    if ($row === null || $row->status !== 'pending' || $row->available_at > now()->toDateTimeString()) {
                        return 0;
                    }
                    $exists = $row->type === self::TYPE
                        ? StudentData::scoped('portal_announcements', $row->school_id)->where('id', $row->subject_id)->whereNotNull('published_at')->exists()
                        : PortalAlertSources::visible($row);
                    $this->attempt($row, $exists ? 'ready' : 'blocked', $exists ? null : 'source_unavailable');

                    return $exists ? 1 : 0;
                }, 3);
            } catch (Throwable) {
                DB::transaction(function () use ($id): void {
                    $row = DB::table('portal_notification_events')->where('id', $id)->lockForUpdate()->first();
                    if ($row !== null && $row->status === 'pending' && $row->available_at <= now()->toDateTimeString()) {
                        $this->attempt($row, $row->attempts >= 2 ? 'failed' : 'pending', 'processing_failed');
                    }
                }, 3);
            }
        }

        return $ready;
    }

    private function attempt(object $event, string $state, ?string $code): void
    {
        $sequence = (int) $event->attempts + 1;
        StudentData::insert('portal_notification_attempts', $event->school_id, [
            'event_id' => $event->id, 'sequence' => $sequence, 'status' => $state, 'failure_code' => $code,
        ]);
        StudentData::update('portal_notification_events', $event->school_id, $event->id, [
            'status' => $state, 'attempts' => $sequence, 'last_failure_code' => $code,
            'available_at' => $state === 'pending' ? now()->addMinutes(5) : $event->available_at,
            'completed_at' => $state === 'pending' ? null : now(),
        ]);
    }

    private static function template(int $school): array
    {
        $row = StudentData::scoped('portal_notification_templates', $school)->where('type', self::TYPE)->first();

        return ['type' => self::TYPE, 'channel' => 'in_app', 'heading' => $row?->heading ?? '{{title}}', 'body' => $row?->body ?? '{{body}}'];
    }
}
