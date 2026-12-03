<?php

namespace App\Http\Controllers;

use App\Http\Requests\MyWork\ListMyWorkRequest;
use App\Models\Assessment;
use App\Models\ClassSession;
use App\Models\Group;
use App\Models\SchoolGrade;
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

        $user = $request->user();
        $own = fn (): Builder => $this->ownClasses($user);

        $page = $own()
            ->with(['group:id,name,school_grade_id', 'group.schoolGrade:id,label', 'subject:id,name'])
            ->when($request->validated('group_id'), fn (Builder $q, $id) => $q->where('group_id', $id))
            ->when($request->validated('subject_id'), fn (Builder $q, $id) => $q->where('subject_id', $id))
            ->when($request->validated('school_grade_id'), fn (Builder $q, $id) => $q->whereHas('group', fn (Builder $g) => $g->where('school_grade_id', $id)))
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
        ], $this->filterOptions($own()));
    }

    /** GET /my-assessments */
    public function assessments(ListMyWorkRequest $request): JsonResponse
    {
        $this->authorize('listOwn', Assessment::class);

        $user = $request->user();
        $own = fn (): Builder => Assessment::query()->where('teacher_id', $user->id);

        $page = $own()
            ->with(['group:id,name,school_grade_id', 'group.schoolGrade:id,label', 'subject:id,name'])
            ->when($request->validated('group_id'), fn (Builder $q, $id) => $q->where('group_id', $id))
            ->when($request->validated('subject_id'), fn (Builder $q, $id) => $q->where('subject_id', $id))
            ->when($request->validated('school_grade_id'), fn (Builder $q, $id) => $q->whereHas('group', fn (Builder $g) => $g->where('school_grade_id', $id)))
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
        ], $this->filterOptions($own()));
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
