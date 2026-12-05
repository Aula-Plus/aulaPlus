<?php

namespace App\Models;

use App\Enums\PersonalProgramType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A student's PTP/PEI (screen 06 «Ajustes y PTP», ClickUp 1dfd3mc4bgc
 * delivery 4, PA-177): a personal program, separate from the accommodations —
 * a general part (who builds it, strengths and learning style, the year's
 * prioritized objectives, attendance mode) and one part per subject
 * (PersonalProgramPart).
 *
 * No end date: `effective_from` plus a yearly review (StudentAnnualReview).
 * Psychopedagogy creates it choosing the co-responsible teacher
 * (`co_teacher_id`); both edit it and each is notified of what the other
 * edits (PersonalProgramPolicy, PersonalProgramEditedNotification).
 *
 * Every free text is about a minor's learning profile (CLAUDE.md rule 11):
 * kept out of the audit diff, never logged. `situation_summary` is read only
 * by psychopedagogy and direction — never sent to the teacher nor the AI
 * (PersonalProgramPolicy::viewSituationSummary).
 */
#[Fillable([
    'student_id', 'type', 'effective_from', 'co_teacher_id',
    'participants', 'strengths', 'prioritized_objectives', 'attendance_mode', 'situation_summary',
    'created_by_id', 'updated_by_id',
])]
class PersonalProgram extends Model
{
    use Auditable, BelongsToSchool;

    /** Free texts of the general part: changed, never their content, in the audit. */
    public const GENERAL_TEXTS = ['participants', 'strengths', 'prioritized_objectives', 'attendance_mode'];

    public static array $auditableExcludeFromDiff = [
        'participants', 'strengths', 'prioritized_objectives', 'attendance_mode', 'situation_summary',
    ];

    protected function casts(): array
    {
        return [
            'type' => PersonalProgramType::class,
            'effective_from' => 'date',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function coTeacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'co_teacher_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(PersonalProgramPart::class);
    }
}
