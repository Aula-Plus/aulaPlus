<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who accompanies a student, with weekly hours and days (screen 10 ›
 * Acompañantes). A record loaded by psychopedagogy, NOT a user account
 * (decision in ClickUp 1dfd3mc4bge): the companion never logs in.
 *
 * The companion's role for that student (ClickUp 1dfd3mc4bge, delivery 2)
 * is one or more `specifications`: subject («Todas» or one), moment and what
 * the companion does. They replaced the single free-text `role`. Everyone
 * who sees the student's file sees them, except that direction never gets
 * what the companion does — «el motivo del acompañamiento»
 * (TherapeuticCompanionPolicy::viewActivity).
 *
 * A companion who stops accompanying is not deleted: they get `ended_on` and
 * stay in the student's history. The current ones are those without an end
 * date (scopeCurrent) — only they count for the student's flag, the active
 * count, direction's list and the file.
 */
#[Fillable(['student_id', 'name', 'weekly_hours', 'days', 'created_by_id'])]
class TherapeuticCompanion extends Model
{
    use Auditable, BelongsToSchool;

    protected function casts(): array
    {
        return [
            'weekly_hours' => 'float',
            'days' => 'array',
            'ended_on' => 'date',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('ended_on');
    }

    public function isCurrent(): bool
    {
        return $this->ended_on === null;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function specifications(): HasMany
    {
        return $this->hasMany(TherapeuticCompanionSpecification::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The specification rows as the viewer may see them: `activity` (what
     * the companion does, «el motivo») only when `$withActivity`.
     *
     * @return list<array<string, mixed>>
     */
    public function presentSpecifications(bool $withActivity): array
    {
        return $this->specifications
            ->map(fn (TherapeuticCompanionSpecification $row): array => [
                'id' => $row->id,
                'subject' => $row->subject ? ['id' => $row->subject->id, 'name' => $row->subject->name] : null,
                'moment' => $row->moment,
                ...($withActivity ? ['activity' => $row->activity] : []),
            ])->values()->all();
    }

    /**
     * Keeps the student's `has_therapeutic_companion` flag (shown in the file
     * header and summarized for the AI as a count) in line with the records.
     */
    public static function syncStudentFlag(Student $student): void
    {
        $has = static::query()->current()->where('student_id', $student->id)->exists();

        if ($student->has_therapeutic_companion !== $has) {
            $student->forceFill(['has_therapeutic_companion' => $has])->save();
        }
    }
}
