<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAssessmentRequest;
use App\Http\Requests\UpdateAssessmentRequest;
use App\Http\Resources\AssessmentResource;
use App\Models\Assessment;
use App\Models\Group;
use App\Models\Material;
use App\Services\Calendar\Follows;
use App\Support\UsageJourney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * CRUD for assessments (docs/prompts/13-evaluaciones-resultados.md §1). Fills
 * the gap left by Session 1: the domain model existed but had no endpoints.
 *
 * Write authorization is layered: the FormRequests enforce the owning-teacher /
 * teaches-group rules (AssessmentPolicy + the group-specific teachesGroup check
 * the spec asks to keep in the request layer). The read endpoints authorize
 * against the parent group / assessment here.
 */
class AssessmentController extends Controller
{
    public function index(Request $request, Group $group, Follows $follows): AnonymousResourceCollection
    {
        $this->authorize('view', $group);

        // Whether the caller follows each one («Seguir», ClickUp 1dfd3mc56kp):
        // whoever sees this list may follow any of its rows (AssessmentPolicy::follow).
        $followed = array_flip($follows->assessmentIds($request->user()));

        // Eager-load `subject` so AssessmentResource can expose `subject_name`
        // (it is `whenLoaded('subject')`; without this the listing never carries
        // the name and the SPA can't render it).
        return AssessmentResource::collection(
            $group->assessments()->with('subject')->latest('administered_at')->get()
                ->each(fn (Assessment $assessment) => $assessment->setAttribute('followed_by_me', isset($followed[$assessment->id])))
        );
    }

    public function store(StoreAssessmentRequest $request, Group $group): JsonResponse
    {
        // The `assessment.created` usage event written on create is the
        // journey's confirmed-creation step (LogsUsageEvents).
        $assessment = UsageJourney::within($request->validated('journey_id'), fn () => Assessment::create([
            ...$request->safe()->except('journey_id'),
            'group_id' => $group->id,
            'teacher_id' => $request->user()->id,
        ]));

        return (new AssessmentResource($assessment->load('subject')))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateAssessmentRequest $request, Assessment $assessment): AssessmentResource
    {
        $assessment->update($request->validated());

        return new AssessmentResource($assessment->load('subject'));
    }

    public function destroy(Assessment $assessment): Response
    {
        $this->authorize('delete', $assessment);

        // Its catalog copy (screen 19) goes with it: left behind, it would stay
        // published with nobody but Psicopedagogía and Dirección able to manage it.
        DB::transaction(function () use ($assessment): void {
            Material::query()->where('assessment_id', $assessment->id)->get()->each->delete();
            $assessment->delete();
        });

        return response()->noContent();
    }
}
