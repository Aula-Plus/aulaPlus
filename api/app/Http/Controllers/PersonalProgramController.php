<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\PersonalProgramRequest;
use App\Models\PersonalProgram;
use App\Models\PersonalProgramPart;
use App\Models\SchoolGrade;
use App\Models\Student;
use App\Models\StudentAnnualReview;
use App\Models\User;
use App\Notifications\PersonalProgramEditedNotification;
use App\Support\SchoolTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PTP/PEI (screen 06 «Ajustes y PTP», ClickUp 1dfd3mc4bgc delivery 4,
 * PA-177): the student's personal program, separate from the accommodations.
 *
 * - `index`: «PTP del colegio» (P06-PTP-03) — student, group, type, the parts
 *   per subject, «vigente desde» and the yearly review, with a filter by
 *   generación (the group's grade). Psychopedagogy only.
 * - `forStudent`: the PTPs of one student that the caller may open (the
 *   student's file).
 * - `show` / `store` / `update`: one PTP, its general part and one part per
 *   subject. Psychopedagogy creates it choosing the co-responsible teacher;
 *   both edit it and each is notified of the other's edits.
 *
 * Authorization: PersonalProgramPolicy. «Síntesis de la situación» is sent
 * only to psychopedagogy and direction (field-level, rule 11). Nothing of a
 * PTP's text is ever logged.
 */
class PersonalProgramController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PersonalProgram::class);
        $filters = $request->validate([
            'school_grade_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $year = SchoolTime::today()->year;

        $programs = PersonalProgram::query()
            ->whereHas('student')
            ->with([
                'student' => fn ($student) => $student->select('id', 'school_id', 'full_name')->with([
                    'groups' => fn ($groups) => $groups->wherePivot('school_year', $year)
                        ->select('groups.id', 'groups.name', 'groups.school_grade_id'),
                ]),
                'parts.subject:id,name',
            ])
            ->get()
            ->sortBy(fn (PersonalProgram $program) => mb_strtolower((string) $program->student?->full_name))
            ->values();

        $grades = SchoolGrade::query()
            ->whereIn('id', $programs->flatMap(fn (PersonalProgram $program) => $program->student->groups->pluck('school_grade_id'))->filter()->unique()->values())
            ->orderBy('position')
            ->get(['id', 'label']);

        if (! empty($filters['school_grade_id'])) {
            $programs = $programs->filter(fn (PersonalProgram $program) => $program->student->groups
                ->contains('school_grade_id', (int) $filters['school_grade_id']))->values();
        }

        $reviews = $this->reviewsFor($programs->pluck('student_id')->unique()->all());

        return response()->json([
            'data' => $programs->map(fn (PersonalProgram $program) => [
                'id' => $program->id,
                'student' => ['id' => $program->student->id, 'name' => $program->student->full_name],
                'group' => ($group = $program->student->groups->first()) ? ['id' => $group->id, 'name' => $group->name] : null,
                'type' => $program->type->value,
                'parts' => $program->parts->map(fn (PersonalProgramPart $part) => [
                    'id' => $part->id,
                    'subject' => ['id' => $part->subject_id, 'name' => $part->subject?->name],
                ])->sortBy('subject.name')->values(),
                'effective_from' => $program->effective_from->toDateString(),
                'annual_review' => $reviews[$program->student_id] ?? null,
            ])->values(),
            'filters' => [
                'grades' => $grades->map(fn (SchoolGrade $grade) => ['id' => $grade->id, 'label' => $grade->label])->values(),
            ],
            'school_year' => $year,
        ]);
    }

    public function forStudent(Request $request, Student $student): JsonResponse
    {
        $this->authorize('viewForStudent', [PersonalProgram::class, $student]);
        $user = $request->user();

        $programs = $student->personalPrograms()
            ->with(['coTeacher:id,name', 'parts.subject:id,name'])
            ->orderByDesc('effective_from')
            ->get()
            ->filter(fn (PersonalProgram $program) => $user->can('view', $program))
            ->values();

        return response()->json([
            'data' => $programs->map(fn (PersonalProgram $program) => [
                'id' => $program->id,
                'type' => $program->type->value,
                'effective_from' => $program->effective_from->toDateString(),
                'co_teacher' => $program->coTeacher ? ['id' => $program->coTeacher->id, 'name' => $program->coTeacher->name] : null,
                'subjects' => $program->parts->map(fn (PersonalProgramPart $part) => $part->subject?->name)->filter()->sort()->values(),
                'can_update' => $user->can('update', $program),
            ]),
            'can_create' => ($canCreate = $user->can('create', [PersonalProgram::class, $student])),
            // Who may be chosen as co-responsible: only for who creates.
            'co_teacher_options' => $canCreate ? $this->coTeacherOptions($student) : [],
        ]);
    }

    public function show(Request $request, PersonalProgram $personalProgram): JsonResponse
    {
        $this->authorize('view', $personalProgram);

        return response()->json(['data' => $this->present($personalProgram, $request->user())]);
    }

    public function store(PersonalProgramRequest $request): JsonResponse
    {
        $student = Student::query()->findOrFail($request->validated('student_id'));
        $this->authorize('create', [PersonalProgram::class, $student]);
        $user = $request->user();
        $coTeacher = $this->coTeacher((int) $request->validated('co_teacher_id'), $student);

        $program = DB::transaction(function () use ($request, $user): PersonalProgram {
            $program = PersonalProgram::create([
                ...$request->safe()->only([
                    'student_id', 'type', 'effective_from', 'co_teacher_id',
                    ...PersonalProgram::GENERAL_TEXTS, 'situation_summary',
                ]),
                'created_by_id' => $user->id,
                'updated_by_id' => $user->id,
            ]);
            $this->syncParts($program, $request->validated('parts') ?? []);

            return $program;
        });

        $coTeacher->notify(new PersonalProgramEditedNotification($program, $user, 'created'));

        return response()->json(['data' => $this->present($program, $user)], 201);
    }

    public function update(PersonalProgramRequest $request, PersonalProgram $personalProgram): JsonResponse
    {
        $this->authorize('update', $personalProgram);
        $user = $request->user();
        $validated = $request->validated();

        $previousCoTeacher = $personalProgram->co_teacher_id;
        if (isset($validated['co_teacher_id']) && (int) $validated['co_teacher_id'] !== $previousCoTeacher) {
            $this->coTeacher((int) $validated['co_teacher_id'], $personalProgram->student()->firstOrFail());
        }

        DB::transaction(function () use ($request, $personalProgram, $user, $validated): void {
            $personalProgram->fill($request->safe()->only([
                'type', 'effective_from', 'co_teacher_id', ...PersonalProgram::GENERAL_TEXTS, 'situation_summary',
            ]));
            $personalProgram->updated_by_id = $user->id;
            $personalProgram->save();

            if (array_key_exists('parts', $validated)) {
                $this->syncParts($personalProgram, $validated['parts'] ?? []);
            }
        });

        $this->notifyTheOther($personalProgram->refresh(), $user, $previousCoTeacher);

        return response()->json(['data' => $this->present($personalProgram, $user)]);
    }

    /**
     * The co-responsible teacher must be a teacher of the school who teaches
     * the student (a group of theirs): otherwise a PTP would open a minor's
     * program to someone who does not teach them.
     */
    protected function coTeacher(int $id, Student $student): User
    {
        $teacher = User::query()->where('school_id', $student->school_id)->find($id);

        if (! $teacher || ! $teacher->hasRole(Role::Teacher->value) || ! $teacher->teachesStudent($student)) {
            throw ValidationException::withMessages([
                'co_teacher_id' => 'Elegí un docente que le dé clase a este alumno.',
            ]);
        }

        return $teacher;
    }

    /**
     * The teachers who teach the student (any group of theirs), the only
     * ones who may be co-responsible.
     *
     * @return list<array{id: int, name: string}>
     */
    protected function coTeacherOptions(Student $student): array
    {
        return $student->groups()
            ->with('teachers:id,name,school_id')
            ->get()
            ->flatMap->teachers
            ->unique('id')
            ->filter(fn (User $teacher) => $teacher->school_id === $student->school_id && $teacher->hasRole(Role::Teacher->value))
            ->sortBy('name')
            ->map(fn (User $teacher) => ['id' => $teacher->id, 'name' => $teacher->name])
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     */
    protected function syncParts(PersonalProgram $program, array $parts): void
    {
        $existing = $program->parts()->get()->keyBy('subject_id');
        $kept = [];

        foreach ($parts as $row) {
            $subjectId = (int) $row['subject_id'];
            $kept[] = $subjectId;
            $values = collect(PersonalProgramPart::TEXTS)
                ->filter(fn (string $field) => array_key_exists($field, $row))
                ->mapWithKeys(fn (string $field) => [$field => $row[$field]])
                ->all();

            $part = $existing->get($subjectId);
            $part
                ? $part->update($values)
                : $program->parts()->create(['subject_id' => $subjectId, ...$values]);
        }

        $existing->except($kept)->each->delete();
    }

    /**
     * PA-177: each co-responsible learns what the other edited. Psychopedagogy
     * editing notifies the co-responsible teacher (a newly chosen one gets
     * «te sumó»); the teacher editing notifies the psychopedagogue who created
     * it, or every psychopedagogue of the school when that person is no
     * longer one.
     */
    protected function notifyTheOther(PersonalProgram $program, User $editor, ?int $previousCoTeacher): void
    {
        if ($editor->hasRole(Role::Psychopedagogue->value)) {
            $teacher = $program->coTeacher()->first();
            // A co-responsible teacher who no longer teaches the student
            // can't open the PTP, so they aren't told about it either.
            if ($teacher && $teacher->id !== $editor->id && $teacher->can('view', $program)) {
                $action = $teacher->id !== $previousCoTeacher ? 'created' : 'edited';
                $teacher->notify(new PersonalProgramEditedNotification($program, $editor, $action));
            }

            return;
        }

        $creator = User::query()
            ->where('school_id', $program->school_id)
            ->find($program->created_by_id);
        $recipients = $creator && $creator->hasRole(Role::Psychopedagogue->value)
            ? collect([$creator])
            : User::role(Role::Psychopedagogue->value)->where('school_id', $program->school_id)->get();

        $recipients
            ->reject(fn (User $recipient) => $recipient->id === $editor->id)
            ->each(fn (User $recipient) => $recipient->notify(new PersonalProgramEditedNotification($program, $editor, 'edited')));
    }

    /**
     * This year's review of each student if there is one, else their last.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{school_year: int, reviewed_on: string|null, reviewed_by: string|null}>
     */
    protected function reviewsFor(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return StudentAnnualReview::query()
            ->whereIn('student_id', $studentIds)
            ->with('reviewedBy:id,name')
            ->orderByDesc('school_year')
            ->get()
            ->groupBy('student_id')
            ->map(fn (Collection $reviews) => [
                'school_year' => $reviews->first()->school_year,
                'reviewed_on' => $reviews->first()->reviewed_on?->toDateString(),
                'reviewed_by' => $reviews->first()->reviewedBy?->name,
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(PersonalProgram $program, User $user): array
    {
        $program->loadMissing(['student:id,school_id,full_name', 'coTeacher:id,name', 'parts.subject:id,name']);
        $year = SchoolTime::today()->year;
        $group = $program->student?->groups()->wherePivot('school_year', $year)->first(['groups.id', 'groups.name']);

        return [
            'id' => $program->id,
            'student' => ['id' => $program->student?->id, 'name' => $program->student?->full_name],
            'group' => $group ? ['id' => $group->id, 'name' => $group->name] : null,
            'type' => $program->type->value,
            'effective_from' => $program->effective_from->toDateString(),
            'co_teacher' => $program->coTeacher ? ['id' => $program->coTeacher->id, 'name' => $program->coTeacher->name] : null,
            'participants' => $program->participants,
            'strengths' => $program->strengths,
            'prioritized_objectives' => $program->prioritized_objectives,
            'attendance_mode' => $program->attendance_mode,
            // Field-level (R5, rule 11): the key is absent for a teacher.
            ...($user->can('viewSituationSummary', PersonalProgram::class)
                ? ['situation_summary' => $program->situation_summary]
                : []),
            'parts' => $program->parts
                ->sortBy(fn (PersonalProgramPart $part) => mb_strtolower((string) $part->subject?->name))
                ->map(fn (PersonalProgramPart $part) => [
                    'id' => $part->id,
                    'subject' => ['id' => $part->subject_id, 'name' => $part->subject?->name],
                    'objectives' => $part->objectives,
                    'contents' => $part->contents,
                    'strategies' => $part->strategies,
                    'achievement_indicator' => $part->achievement_indicator,
                    'teacher_notes' => $part->teacher_notes,
                ])->values(),
            'can' => [
                'update' => $user->can('update', $program),
                'manage' => $user->can('manage', $program),
                'edit_situation_summary' => $user->hasRole(Role::Psychopedagogue->value),
            ],
            'co_teacher_options' => $user->can('manage', $program) && $program->student
                ? $this->coTeacherOptions($program->student)
                : [],
            'updated_at' => $program->updated_at?->toIso8601String(),
        ];
    }
}
