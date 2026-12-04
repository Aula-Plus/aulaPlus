<?php

namespace App\Http\Controllers;

use App\Enums\AccommodationReviewStatus;
use App\Enums\ProposalStatus;
use App\Http\Requests\AccommodationInboxRequest;
use App\Http\Resources\AccommodationResource;
use App\Models\Accommodation;
use App\Models\AccommodationProposal;
use App\Models\Student;
use App\Support\SchoolTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * «Ajustes y PTP» › Ajustes (screen 06, ClickUp 1dfd3mc4bgc): psychopedagogy's
 * own inbox with every accommodation of the school — those waiting to be
 * confirmed and those in force — next to its student and current group.
 *
 * Only psychopedagogy reaches it (AccommodationPolicy::viewInbox, enforced in
 * the FormRequest): a list of students with their accommodations and barriers,
 * out of each student's file, is the roster the screen's red line keeps away
 * from teachers. The actions themselves reuse the existing endpoints and
 * policies (confirm/return/reject a direction proposal, edit, switch off).
 *
 * Since delivery 3 (PA-144) it answers in two parts: «Te toca», the open
 * proposals (pending or returned) waiting for psychopedagogy, and below, per
 * student (paginated by student), the accommodations in force — or the
 * rejected / switched-off ones when the status filter asks for them. The
 * filters (status, group, type) apply to both.
 *
 * Each row carries an `inbox_status`, derived from the stored fields:
 * - pending / returned / rejected: a direction proposal in that state.
 *   Withdrawn proposals are direction's own record and are left out.
 * - in_force: confirmed (or registered by psychopedagogy) and effective.
 * - inactive («De baja»): confirmed but switched off.
 *
 * `report_proposals` are the reports whose AI-read accommodations are still
 * waiting: only the report's upload date and how many, never the file name
 * (P06-DEC-14) nor the proposals' content — they are reviewed in the file.
 */
class AccommodationInboxController extends Controller
{
    public const STATUSES = ['in_force', 'pending', 'returned', 'rejected', 'inactive'];

    /** The states of «Te toca»: what is waiting for psychopedagogy. */
    public const TO_DO_STATUSES = ['pending', 'returned'];

    /** The states listed per student below «Te toca»; the first is the default. */
    public const STUDENT_STATUSES = ['in_force', 'rejected', 'inactive'];

    /** Students per page in «Vigentes por alumno». */
    public const PER_PAGE = 25;

    public function index(AccommodationInboxRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $year = SchoolTime::today()->year;
        $status = $filters['status'] ?? null;

        // «Te toca» (PA-144): the open proposals, oldest first, whatever the
        // page; empty when the status filter asks for something else.
        $toDoStatuses = $status === null ? self::TO_DO_STATUSES : array_intersect(self::TO_DO_STATUSES, [$status]);
        $toDo = $toDoStatuses === []
            ? collect()
            : $this->accommodations($filters, $year)
                ->whereIn('review_status', $toDoStatuses)
                ->with(['student' => fn ($student) => $student->select('id', 'school_id', 'full_name'), ...$this->groupRelation('student.groups', $year)])
                ->orderBy('id')
                ->get()
                ->map(fn (Accommodation $accommodation): array => $this->row($request, $accommodation, $accommodation->student))
                ->values();

        // Below, per student (PA-144): the accommodations in force by default,
        // or the rejected / switched-off ones when the filter asks for them.
        $studentStatus = $status === null ? self::STUDENT_STATUSES[0] : (in_array($status, self::STUDENT_STATUSES, true) ? $status : null);
        $students = $studentStatus === null
            ? null
            : $this->studentsWith($filters, $studentStatus, $year);

        return response()->json([
            'to_do' => $toDo,
            'report_proposals' => $this->reportProposals($filters, $year),
            'students_status' => $studentStatus,
            'students' => $students === null ? [] : collect($students->items())
                ->map(fn (Student $student): array => [
                    'student' => ['id' => $student->id, 'name' => $student->full_name],
                    'group' => $this->group($student),
                    'count' => $student->accommodations->count(),
                    'accommodations' => $student->accommodations
                        ->map(fn (Accommodation $accommodation): array => $this->row($request, $accommodation, $student))
                        ->values(),
                ])
                ->values(),
            'meta' => [
                'current_page' => $students?->currentPage() ?? 1,
                'last_page' => $students?->lastPage() ?? 1,
                'total' => $students?->total() ?? 0,
            ],
        ]);
    }

    /**
     * The school's accommodations of students still on the roll (a withdrawn,
     * soft-deleted student's leave the inbox, as they leave the annual review:
     * whereHas honours SoftDeletes and the SchoolScope), with the group and
     * type filters and what every row shows.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Accommodation>
     */
    protected function accommodations(array $filters, int $year): Builder
    {
        $query = Accommodation::query()
            ->whereHas('student')
            ->with($this->rowRelations());

        $this->applyCategory($query, $filters);

        if (isset($filters['group_id'])) {
            $query->whereHas('student.groups', fn (Builder $groups) => $groups
                ->where('groups.id', $filters['group_id'])
                ->where('group_student.school_year', $year));
        }

        return $query;
    }

    /**
     * Students with at least one accommodation in the given state (and type),
     * by name, each with those accommodations.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Student>
     */
    protected function studentsWith(array $filters, string $status, int $year): LengthAwarePaginator
    {
        $matching = function (Builder $query) use ($filters, $status): void {
            $this->applyCategory($query, $filters);
            $this->applyStatus($query, $status);
        };

        $query = Student::query()
            ->select('id', 'school_id', 'full_name')
            ->whereHas('accommodations', $matching)
            ->with([
                'accommodations' => function (HasMany $relation) use ($matching): void {
                    $matching($relation->getQuery());
                    $relation->with($this->rowRelations())->orderBy('id');
                },
                ...$this->groupRelation('groups', $year),
            ])
            ->orderBy('full_name')
            ->orderBy('id');

        if (isset($filters['group_id'])) {
            $query->whereHas('groups', fn (Builder $groups) => $groups
                ->where('groups.id', $filters['group_id'])
                ->where('group_student.school_year', $year));
        }

        return $query->paginate(self::PER_PAGE);
    }

    /**
     * @return list<string>
     */
    protected function rowRelations(): array
    {
        return [
            'subjects',
            'proposedBy:id,name',
            'reviewedBy:id,name',
            'createdBy:id,name',
            'latestReviewEvent',
            'submittedReviewEvent',
            'barriers:id,description',
        ];
    }

    /**
     * @return array<string, \Closure>
     */
    protected function groupRelation(string $relation, int $year): array
    {
        return [$relation => fn ($groups) => $groups->wherePivot('school_year', $year)->select('groups.id', 'groups.name')];
    }

    /**
     * @param  Builder<Accommodation>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyCategory(Builder $query, array $filters): void
    {
        if (isset($filters['category'])) {
            $filters['category'] === 'none'
                ? $query->whereNull('category')
                : $query->where('category', $filters['category']);
        }
    }

    /**
     * The status filter runs in SQL (mirror of status()), so a daily look
     * never hydrates every accommodation of the school.
     *
     * @param  Builder<Accommodation>  $query
     */
    protected function applyStatus(Builder $query, string $status): void
    {
        match ($status) {
            'rejected' => $query->where('review_status', AccommodationReviewStatus::Rejected->value),
            'in_force' => $query->effective(),
            // Confirmed but not effective, spelled out instead of NOT(effective)
            // so a NULL `approved` doesn't fall out through SQL's three-valued logic.
            'inactive' => $query->confirmed()->where(fn (Builder $off) => $off
                ->where('accommodations.active', false)
                ->orWhere(fn (Builder $unapproved) => $unapproved
                    ->where('accommodations.requires_external_approval', true)
                    ->where(fn (Builder $approval) => $approval
                        ->whereNull('accommodations.approved')
                        ->orWhere('accommodations.approved', false)))),
            default => null,
        };
    }

    /**
     * One accommodation as the inbox shows it.
     *
     * @return array<string, mixed>
     */
    protected function row(AccommodationInboxRequest $request, Accommodation $accommodation, ?Student $student): array
    {
        return [
            ...(new AccommodationResource($accommodation))->resolve($request),
            'inbox_status' => $this->status($accommodation),
            'student' => ['id' => $student?->id, 'name' => $student?->full_name],
            'group' => $this->group($student),
            'barriers' => $accommodation->barriers
                ->map(fn ($barrier): array => ['id' => $barrier->id, 'description' => $barrier->description])
                ->values(),
            'confirmed_by_name' => $this->confirmedBy($accommodation),
        ];
    }

    protected function status(Accommodation $accommodation): string
    {
        return match ($accommodation->review_status) {
            AccommodationReviewStatus::Pending => 'pending',
            AccommodationReviewStatus::Returned => 'returned',
            AccommodationReviewStatus::Rejected => 'rejected',
            default => $accommodation->isEffective() ? 'in_force' : 'inactive',
        };
    }

    /**
     * «Confirmó»: who confirmed a direction proposal, or who registered it
     * when psychopedagogy created it already in force.
     */
    protected function confirmedBy(Accommodation $accommodation): ?string
    {
        if ($accommodation->review_status === AccommodationReviewStatus::Confirmed) {
            return $accommodation->reviewedBy?->name;
        }

        return $accommodation->review_status === null ? $accommodation->createdBy?->name : null;
    }

    /**
     * @return array{id: int, name: string}|null
     */
    protected function group(?Student $student): ?array
    {
        $group = $student?->groups->first();

        return $group ? ['id' => $group->id, 'name' => $group->name] : null;
    }

    /**
     * Reports with AI-read accommodations still waiting for psychopedagogy.
     * Shown only while the status filter allows pending rows, and narrowed by
     * the group filter; the category filter does not apply (a report groups
     * proposals of several types).
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    protected function reportProposals(array $filters, int $year): array
    {
        if (isset($filters['status']) && $filters['status'] !== 'pending') {
            return [];
        }

        $query = AccommodationProposal::query()
            ->whereHas('student')
            ->where('status', ProposalStatus::Pending->value)
            ->with([
                'reportDocument:id,created_at',
                'student' => fn ($student) => $student->select('id', 'school_id', 'full_name'),
                'student.groups' => fn ($groups) => $groups->wherePivot('school_year', $year)->select('groups.id', 'groups.name'),
            ]);

        if (isset($filters['group_id'])) {
            $query->whereHas('student.groups', fn (Builder $groups) => $groups
                ->where('groups.id', $filters['group_id'])
                ->where('group_student.school_year', $year));
        }

        return $query->get()
            ->groupBy('report_document_id')
            ->map(function ($proposals) {
                $first = $proposals->first();

                return [
                    'report_id' => $first->report_document_id,
                    'student' => ['id' => $first->student?->id, 'name' => $first->student?->full_name],
                    'group' => $this->group($first->student),
                    'uploaded_on' => $first->reportDocument?->created_at
                        ?->setTimezone(SchoolTime::timezone())->toDateString(),
                    'pending_count' => $proposals->count(),
                ];
            })
            ->values()
            ->all();
    }
}
