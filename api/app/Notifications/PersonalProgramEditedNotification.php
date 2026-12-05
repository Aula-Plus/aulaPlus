<?php

namespace App\Notifications;

use App\Models\PersonalProgram;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * «[Persona] editó el PTP/PEI de [alumno]» / «te sumó como corresponsable»
 * (ClickUp 1dfd3mc4bgc delivery 4, PA-177): psychopedagogy and the
 * co-responsible teacher each learn what the other changed. The payload
 * carries ids, the action and the editor's name only — never the student's
 * name nor any text of the PTP (CLAUDE.md rule 11, screen 22 red line).
 * NotificationController resolves the student's name at read time for a
 * recipient who may still see the student.
 */
class PersonalProgramEditedNotification extends Notification
{
    public function __construct(
        protected PersonalProgram $program,
        protected User $editor,
        protected string $action,
    ) {}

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
        return [
            'type' => 'personal_program_edited',
            'action' => $this->action,
            'personal_program_id' => $this->program->id,
            'student_id' => $this->program->student_id,
            'edited_by_name' => $this->editor->name,
        ];
    }
}
