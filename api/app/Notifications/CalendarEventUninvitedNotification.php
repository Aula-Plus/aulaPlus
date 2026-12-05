<?php

namespace App\Notifications;

use App\Models\CalendarEvent;
use App\Models\User;
use App\Support\SchoolTime;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;

/**
 * «Te sacaron de…» (ClickUp 1dfd3mc4bge delivery 2, R4): a meeting of
 * psychopedagogy's agenda was edited and you are no longer cited, so it left
 * your calendar. Sent by App\Services\Calendar\MeetingEvents to each person
 * taken out of the meeting (never to whoever made the change).
 *
 * The payload is a snapshot taken before the edit — what it was, its
 * school-local date and time as you knew them, and who took you out. Never
 * the student the meeting is about, nor anything of its content (R5,
 * CLAUDE.md rule 11).
 */
class CalendarEventUninvitedNotification extends Notification
{
    /** @var array<string, mixed> */
    protected array $payload;

    public function __construct(CalendarEvent $event, ?User $removedBy = null)
    {
        $local = CarbonImmutable::instance($event->start_at)->setTimezone(SchoolTime::timezone());

        $this->payload = [
            'type' => 'calendar_event_uninvited',
            'event_type' => $event->type,
            'title' => $event->title,
            'date' => $local->toDateString(),
            'time' => $event->all_day ? null : $local->format('H:i'),
            'removed_by_id' => $removedBy?->id,
            'removed_by_name' => $removedBy?->name,
        ];
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }
}
