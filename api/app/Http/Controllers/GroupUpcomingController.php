<?php

namespace App\Http\Controllers;

use App\Enums\ClassSessionStatus;
use App\Models\Assessment;
use App\Models\ClassSession;
use App\Models\Group;
use App\Services\Calendar\Follows;
use App\Support\SchoolTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «Próximas clases y evaluaciones» of a group (screen 21, PA-124, ClickUp
 * 1dfd3mc56kp entrega 2): the classes and assessments of the next two weeks,
 * so Psicopedagogía and Dirección (and the group's teachers) reach them from
 * the group profile and the student profile to «Seguir» them.
 *
 * Whoever can see the group reaches the list; each row is re-checked against
 * its own policy (a class: `view`, so a teacher of the group only gets the
 * classes of the subjects they teach; an assessment: `follow`, the rule of
 * the group's «Evaluaciones» list). Cancelled classes are left out. It never
 * widens access, and carries no student data.
 */
class GroupUpcomingController extends Controller
{
    /** How far ahead the list looks, in days (Eitán, 29/11/2026: «las próximas 2 semanas»). */
    public const DAYS_AHEAD = 14;

    public function index(Request $request, Group $group, Follows $follows): JsonResponse
    {
        $this->authorize('view', $group);

        $user = $request->user();
        $from = SchoolTime::today();
        $until = $from->addDays(self::DAYS_AHEAD);

        $followedClasses = array_flip($follows->classSessionIds($user));
        $followedAssessments = array_flip($follows->assessmentIds($user));

        $classes = ClassSession::query()
            ->with(['group', 'subject:id,name'])
            ->where('group_id', $group->id)
            ->where('status', '!=', ClassSessionStatus::Cancelled->value)
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString())
            ->orderBy('date')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->filter(fn (ClassSession $class): bool => $user->can('view', $class))
            ->map(fn (ClassSession $class): array => [
                'id' => $class->id,
                'title' => $class->title,
                'subject' => $class->subject ? ['id' => $class->subject->id, 'name' => $class->subject->name] : null,
                'date' => $class->date->toDateString(),
                'time' => $class->start_time,
                'followed' => isset($followedClasses[$class->id]),
            ]);

        $assessments = Assessment::query()
            ->with(['group', 'subject:id,name'])
            ->where('group_id', $group->id)
            ->whereDate('administered_at', '>=', $from->toDateString())
            ->whereDate('administered_at', '<=', $until->toDateString())
            ->orderBy('administered_at')
            ->orderBy('id')
            ->get()
            // The same rule as the group's «Evaluaciones» list and «Seguir».
            ->filter(fn (Assessment $assessment): bool => $user->can('follow', $assessment))
            ->map(fn (Assessment $assessment): array => [
                'id' => $assessment->id,
                'type' => $assessment->type->value,
                'subject' => $assessment->subject ? ['id' => $assessment->subject->id, 'name' => $assessment->subject->name] : null,
                'date' => $assessment->administered_at->toDateString(),
                'followed' => isset($followedAssessments[$assessment->id]),
            ]);

        return response()->json(['data' => [
            'group' => ['id' => $group->id, 'name' => $group->name],
            'from' => $from->toDateString(),
            'until' => $until->toDateString(),
            'classes' => $classes->values(),
            'assessments' => $assessments->values(),
        ]]);
    }
}
