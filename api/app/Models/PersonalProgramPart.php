<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One subject's part of a PTP/PEI (P06-PTP-04): the prioritized objectives in
 * the subject, the contents to cover, adaptation and strategies, the
 * achievement indicator and the open field the teacher fills (when it shows
 * up in the regular program and how it crosses the class). Linking a part to
 * a unit of the annual program comes with delivery 5.
 *
 * All free texts are about a minor (CLAUDE.md rule 11): out of the audit diff.
 */
#[Fillable(['personal_program_id', 'subject_id', 'objectives', 'contents', 'strategies', 'achievement_indicator', 'teacher_notes'])]
class PersonalProgramPart extends Model
{
    use Auditable, BelongsToSchool;

    public const TEXTS = ['objectives', 'contents', 'strategies', 'achievement_indicator', 'teacher_notes'];

    public static array $auditableExcludeFromDiff = self::TEXTS;

    public function program(): BelongsTo
    {
        return $this->belongsTo(PersonalProgram::class, 'personal_program_id');
    }

    /** A soft-deleted subject still names the part it was written for. */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class)->withTrashed();
    }
}
