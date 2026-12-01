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
 * `activity` is «el motivo del acompañamiento» of screen 10: what the
 * companion is there for. Direction never receives it — it sees who comes
 * in, for which subject and when (TherapeuticCompanionPolicy::viewActivity).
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
