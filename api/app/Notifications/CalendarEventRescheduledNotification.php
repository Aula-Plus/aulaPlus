<?php

namespace App\Notifications;

use App\Models\CalendarEvent;
use App\Models\User;
use App\Support\SchoolTime;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;

/**
 * «Cambió «…»: ahora es el [fecha] a las [hora]» (ClickUp 1dfd3mc56kp entrega
 * 2, Eitán 28/11): the date or time of a shared event changed. Sent by
 * App\Services\Calendar\EventParticipants::notifyRescheduled to every
 * participant but whoever changed it. A change of place or detail does not
 * notify.
 *
 * The payload is the event's new school-local date and time and its title;
 * never the student the event may name, nor its description (CLAUDE.md
 * rule 11).
 */
class CalendarEventRescheduledNotification extends Notification
{
    /** @var array<string, mixed> */
    protected array $payload;

    public function __construct(CalendarEvent $event, ?User $changedBy = null)
    {
        $local = CarbonImmutable::instance($event->start_at)->setTimezone(SchoolTime::timezone());

        $this->payload = [
            'type' => 'calendar_event_rescheduled',
            'calendar_event_id' => $event->id,
            'event_type' => $event->type,
            'title' => $event->title,
            'date' => $local->toDateString(),
            'time' => $event->all_day ? null : $local->format('H:i'),
            'changed_by_id' => $changedBy?->id,
            'changed_by_name' => $changedBy?->name,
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
