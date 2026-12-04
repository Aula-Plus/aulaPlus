<?php

namespace App\Http\Controllers;

use App\Http\Requests\MyWork\ListMyWorkRequest;
use App\Models\Assessment;
use App\Models\ClassSession;
use App\Models\Group;
use App\Models\SchoolGrade;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv, delivery 1): every
 * class and assessment of a teacher, accumulated, with filters by group,
 * «generación» (the group's grade), subject and status or assessment type.
 * Delivery 2 adds the same lists for Psicopedagogía and Dirección (read-only):
 * the ones of a group, in its profile, and the ones of a student, in their
 * profile (ClassSessionPolicy::listSchoolWide / AssessmentPolicy::listSchoolWide).
 *
 * Ownership is the same as elsewhere: a class is the teacher's when they lead
 * its group for its subject (ClassSessionController::index,
 * ClassSessionPolicy::update); an assessment, when they created it
 * (AssessmentPolicy). Tenancy comes from the school scope of each model.
 */
class MyWorkController extends Controller
{
    public const PER_PAGE = 25;

    /** GET /my-class-sessions */
    public function classes(ListMyWorkRequest $request): JsonResponse
    {
        $this->authorize('listOwn', ClassSession::class);

        return $this->listClasses($request, fn (): Builder => $this->ownClasses($request->user()));
    }

    /** GET /my-assessments */
    public function assessments(ListMyWorkRequest $request): JsonResponse
    {
        $this->authorize('listOwn', Assessment::class);

        $userId = $request->user()->id;

        return $this->listAssessments($request, fn (): Builder => Assessment::query()->where('teacher_id', $userId));
    }

    /** GET /groups/{group}/work/class-sessions (delivery 2: Psicopedagogía and Dirección) */
    public function groupClasses(ListMyWorkRequest $request, Group $group): JsonResponse
    {
        $this->authorize('view', $group);
        $this->authorize('listSchoolWide', ClassSession::class);

        return $this->listClasses($request, fn (): Builder => ClassSession::query()->where('group_id', $group->id));
    }

    /** GET /groups/{group}/work/assessments (delivery 2: Psicopedagogía and Dirección) */
    public function groupAssessments(ListMyWorkRequest $request, Group $group): JsonResponse
    {
        $this->authorize('view', $group);
        $this->authorize('listSchoolWide', Assessment::class);

        return $this->listAssessments($request, fn (): Builder => Assessment::query()->where('group_id', $group->id));
    }

    /**
     * GET /students/{student}/work/class-sessions (delivery 2): the classes
     * «asociadas a ese alumno» are those of every group the student has been
     * in (group_student, any year).
     */
    public function studentClasses(ListMyWorkRequest $request, Student $student): JsonResponse
    {
        $this->authorize('view', $student);
        $this->authorize('listSchoolWide', ClassSession::class);

        $groupIds = $this->studentGroupIds($student);

        return $this->listClasses($request, fn (): Builder => ClassSession::query()->whereIn('group_id', $groupIds));
    }

    /** GET /students/{student}/work/assessments (delivery 2): the assessments of the student's groups. */
    public function studentAssessments(ListMyWorkRequest $request, Student $student): JsonResponse
    {
        $this->authorize('view', $student);
        $this->authorize('listSchoolWide', Assessment::class);

        $groupIds = $this->studentGroupIds($student);

        return $this->listAssessments($request, fn (): Builder => Assessment::query()->whereIn('group_id', $groupIds));
    }

    /**
     * @param  callable(): Builder<ClassSession>  $base
     */
    protected function listClasses(ListMyWorkRequest $request, callable $base): JsonResponse
    {
        $page = $this->applyCommonFilters($request, $base())
            ->when($request->validated('status'), fn (Builder $q, $status) => $q->where('status', $status))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return $this->respond($page, fn (ClassSession $class): array => [
            'id' => $class->id,
            'title' => $class->title,
            'date' => $class->date->toDateString(),
            'status' => $class->status->value,
            'closing_result' => $class->closing_result?->value,
            'group' => $this->groupRef($class->group),
            'subject' => $class->subject ? ['id' => $class->subject->id, 'name' => $class->subject->name] : null,
        ], $this->filterOptions($base()));
    }

    /**
     * @param  callable(): Builder<Assessment>  $base
     */
    protected function listAssessments(ListMyWorkRequest $request, callable $base): JsonResponse
    {
        $page = $this->applyCommonFilters($request, $base())
            ->when($request->validated('type'), fn (Builder $q, $type) => $q->where('type', $type))
            ->orderByRaw('administered_at desc nulls last')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return $this->respond($page, fn (Assessment $assessment): array => [
            'id' => $assessment->id,
            'purpose' => $assessment->purpose,
            'type' => $assessment->type->value,
            'administered_at' => $assessment->administered_at?->toDateString(),
            'group' => $this->groupRef($assessment->group),
            'subject' => $assessment->subject ? ['id' => $assessment->subject->id, 'name' => $assessment->subject->name] : null,
        ], $this->filterOptions($base()));
    }

    /**
     * Group, «generación» and subject filters, shared by every list.
     *
     * @template TModel of ClassSession|Assessment
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function applyCommonFilters(ListMyWorkRequest $request, Builder $query): Builder
    {
        return $query
            ->with(['group:id,name,school_grade_id', 'group.schoolGrade:id,label', 'subject:id,name'])
            ->when($request->validated('group_id'), fn (Builder $q, $id) => $q->where('group_id', $id))
            ->when($request->validated('subject_id'), fn (Builder $q, $id) => $q->where('subject_id', $id))
            ->when($request->validated('school_grade_id'), fn (Builder $q, $id) => $q->whereHas('group', fn (Builder $g) => $g->where('school_grade_id', $id)));
    }

    /**
     * The ids of every group the student has been in (any school year). The
     * groups go through the school scope, so only the caller's school counts.
     *
     * @return list<int>
     */
    protected function studentGroupIds(Student $student): array
    {
        return $student->groups()->pluck('groups.id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * The classes of the group-subjects the teacher leads.
     *
     * @return Builder<ClassSession>
     */
    protected function ownClasses(User $user): Builder
    {
        return ClassSession::query()->whereExists(function (QueryBuilder $query) use ($user): void {
            $query->selectRaw('1')
                ->from('group_teacher')
                ->whereColumn('group_teacher.group_id', 'class_sessions.group_id')
                ->where('group_teacher.teacher_id', $user->id)
                ->where(fn (QueryBuilder $inner) => $inner
                    ->whereNull('class_sessions.subject_id')
                    ->orWhereColumn('group_teacher.subject_id', 'class_sessions.subject_id'));
        });
    }

    /**
     * The values the filters can take: the groups, grades and subjects that
     * appear in the teacher's own list (unfiltered), so no option is empty.
     *
     * @param  Builder<ClassSession>|Builder<Assessment>  $own
     * @return array<string, list<array<string, mixed>>>
     */
    protected function filterOptions(Builder $own): array
    {
        $groupIds = (clone $own)->whereNotNull('group_id')->distinct()->pluck('group_id');
        $subjectIds = (clone $own)->whereNotNull('subject_id')->distinct()->pluck('subject_id');

        $groups = Group::query()->whereIn('id', $groupIds)->orderBy('name')->get(['id', 'name', 'school_grade_id']);

        return [
            'groups' => $groups->map(fn (Group $group): array => ['id' => $group->id, 'name' => $group->name])->values()->all(),
            'grades' => SchoolGrade::query()
                ->whereIn('id', $groups->pluck('school_grade_id')->filter()->unique()->values())
                ->orderBy('position')
                ->get(['id', 'label'])
                ->map(fn (SchoolGrade $grade): array => ['id' => $grade->id, 'label' => $grade->label])
                ->values()
                ->all(),
            'subjects' => Subject::query()
                ->whereIn('id', $subjectIds)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Subject $subject): array => ['id' => $subject->id, 'name' => $subject->name])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{id: int, name: string, grade: ?string}|null
     */
    protected function groupRef(?Group $group): ?array
    {
        return $group ? ['id' => $group->id, 'name' => $group->name, 'grade' => $group->schoolGrade?->label] : null;
    }

    /**
     * @param  LengthAwarePaginator<int, ClassSession|Assessment>  $page
     * @param  array<string, list<array<string, mixed>>>  $filters
     */
    protected function respond(LengthAwarePaginator $page, callable $row, array $filters): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($row)->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'filters' => $filters,
        ]);
    }
}
