<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of a therapeutic companion's role for their student (ClickUp
 * 1dfd3mc4bge, delivery 2): in which subject (`subject_id`, null = «Todas»),
 * at which moment (free text) and what the companion does (free text,
 * `activity`). A companion has one or more of them, written by
 * psychopedagogy as a whole (TherapeuticCompanionController).
 *
 * `activity` is the companion's role with the student (in class, in
 * assessments or in any activity), not «el motivo del acompañamiento» (why
 * the student has a companion, a separate field that does not exist yet).
 * Psychopedagogy, direction and the student's teachers read it
 * (TherapeuticCompanionPolicy::viewActivity; Eitán, 03/12).
 * Both free texts describe a minor's support (CLAUDE.md rule 11), so they are
 * kept out of the audit diff.
 */
#[Fillable(['therapeutic_companion_id', 'subject_id', 'moment', 'activity', 'position'])]
class TherapeuticCompanionSpecification extends Model
{
    use Auditable, BelongsToSchool;

    public static array $auditableExcludeFromDiff = ['moment', 'activity'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    public function companion(): BelongsTo
    {
        return $this->belongsTo(TherapeuticCompanion::class, 'therapeutic_companion_id');
    }

    /** A soft-deleted subject still names the row it was picked for. */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class)->withTrashed();
    }
}
