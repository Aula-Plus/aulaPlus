<?php

namespace App\Enums;

/**
 * «Programada» / «Realizada» (P10-AGE-02) / «Cancelada» (ClickUp 1dfd3mc4bge
 * delivery 2: a scheduled meeting is cancelled from the agenda; it stays
 * listed, leaves every calendar and is no longer edited nor completed).
 */
enum PsychopedagogyMeetingStatus: string
{
    case Scheduled = 'scheduled';
    case Done = 'done';
    case Cancelled = 'cancelled';
}
