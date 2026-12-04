<?php

namespace App\Http\Controllers;

use App\Http\Requests\EndTherapeuticCompanionRequest;
use App\Http\Requests\TherapeuticCompanionRequest;
use App\Models\Student;
use App\Models\TherapeuticCompanion;
use App\Support\SchoolTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Screen 10 › Acompañantes (ClickUp 1dfd3mc4bge): who accompanies each
 * student, with weekly hours, days and the companion's role for that student
 * (`specifications`: subject, moment, what the companion does). Psychopedagogy
 * assigns, edits and ends a companion (an end date, never a delete) and reads
 * the history; direction reads the current companions only — the ended ones
 * are left out server-side — with the full role rows, what the companion
 * does included (TherapeuticCompanionPolicy::viewActivity; Eitán, 03/12). A
 * teacher gets 403.
 */
class TherapeuticCompanionController extends Controller
{
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', TherapeuticCompanion::class);
        $year = SchoolTime::today()->year;
        $withHistory = request()->user()->can('viewHistory', TherapeuticCompanion::class);

        $withActivity = request()->user()->can('viewActivity', TherapeuticCompanion::class);

        $companions = TherapeuticCompanion::query()
            ->with(['specifications.subject:id,name', 'student' => fn ($student) => $student->select('id', 'school_id', 'full_name')->with([
                'groups' => fn ($groups) => $groups->wherePivot('school_year', $year)->select('groups.id', 'groups.name'),
            ])])
            // A removed (soft-deleted) student's companions are not active.
            ->whereHas('student')
            ->when(! $withHistory, fn ($query) => $query->current())
            // Current first, then the history from the most recently ended.
            ->orderByRaw('ended_on is not null')
            ->orderByDesc('ended_on')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $companions->map(fn (TherapeuticCompanion $companion) => $this->present($companion, $withActivity))->values(),
        ]);
    }

    public function store(TherapeuticCompanionRequest $request): JsonResponse
    {
        $student = Student::query()->findOrFail($request->validated('student_id'));
        $this->authorize('create', [TherapeuticCompanion::class, $student]);

        $companion = DB::transaction(function () use ($request, $student): TherapeuticCompanion {
            $companion = TherapeuticCompanion::create([
                ...$request->safe()->only(['student_id', 'name', 'weekly_hours', 'days']),
                'created_by_id' => $request->user()->id,
            ]);
            $this->syncSpecifications($companion, $request->specificationRows() ?? []);
            TherapeuticCompanion::syncStudentFlag($student);

            return $companion;
        });

        return response()->json(['data' => $this->present($companion->load(['student.groups', 'specifications.subject']))], 201);
    }

    public function update(TherapeuticCompanionRequest $request, TherapeuticCompanion $companion): JsonResponse
    {
        $this->authorize('update', $companion);

        DB::transaction(function () use ($request, $companion): void {
            $companion->update($request->safe()->only(['name', 'weekly_hours', 'days']));
            $rows = $request->specificationRows();
            if ($rows !== null) {
                $this->syncSpecifications($companion, $rows);
            }
        });

        return response()->json(['data' => $this->present($companion->load(['student.groups', 'specifications.subject']))]);
    }

    /**
     * «Dejó de acompañar»: the record gets an end date and stays in the
     * student's history (authorized in the FormRequest).
     */
    public function end(EndTherapeuticCompanionRequest $request, TherapeuticCompanion $companion): JsonResponse
    {
        DB::transaction(function () use ($request, $companion): void {
            $companion->forceFill([
                'ended_on' => $request->validated('ended_on'),
                'ended_by_id' => $request->user()->id,
            ])->save();
            if ($companion->student !== null) {
                TherapeuticCompanion::syncStudentFlag($companion->student);
            }
        });

        return response()->json(['data' => $this->present($companion->load(['student.groups', 'specifications.subject']))]);
    }

    /**
     * Replace every row with `$rows` (the request's, in order). Each row is
     * its own record, so the companion's school is set by BelongsToSchool.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    protected function syncSpecifications(TherapeuticCompanion $companion, array $rows): void
    {
        $companion->specifications()->get()->each->delete();
        foreach ($rows as $row) {
            $companion->specifications()->create($row);
        }
        $companion->unsetRelation('specifications');
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(TherapeuticCompanion $companion, ?bool $withActivity = null): array
    {
        $withActivity ??= request()->user()->can('viewActivity', TherapeuticCompanion::class);
        $group = $companion->student?->groups->first();

        return [
            'id' => $companion->id,
            'name' => $companion->name,
            'student' => $companion->student ? ['id' => $companion->student->id, 'name' => $companion->student->full_name] : null,
            'group' => $group ? ['id' => $group->id, 'name' => $group->name] : null,
            'weekly_hours' => $companion->weekly_hours,
            'days' => $companion->days,
            'specifications' => $companion->presentSpecifications($withActivity),
            'ended_on' => $companion->ended_on?->toDateString(),
        ];
    }
}
