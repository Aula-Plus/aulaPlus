<?php

namespace App\Http\Controllers;

use App\Http\Requests\StudentPerformanceTimelineRequest;
use App\Http\Resources\StudentAssessmentResultResource;
use App\Models\Student;
use App\Services\PerformanceTimelineBuilder;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/students/{student}/performance-timeline?from=&to=
 * (docs/prompts/20-linea-tiempo-alumno.md §1).
 *
 * Read-only aggregator that feeds the Perfil de alumno chart (Session 14,
 * frontend): the `results` performance line plus a single `marks` array
 * combining the six sources built in Sessions 3/6/8/9 and the pre-existing
 * Barrier/CalendarEvent models. Authorization (StudentPolicy::view, same as
 * the tracking view) is enforced by the FormRequest; the finer clinical /
 * comment-visibility gating of individual mark types lives in
 * PerformanceTimelineBuilder.
 */
class StudentPerformanceTimelineController extends Controller
{
    public function show(
        StudentPerformanceTimelineRequest $request,
        Student $student,
        PerformanceTimelineBuilder $builder,
    ): JsonResponse {
        $timeline = $builder->build(
            $student,
            $request->user(),
            $request->validated('from'),
            $request->validated('to'),
            $request->validated('subject_id') !== null ? (int) $request->validated('subject_id') : null,
        );

        return response()->json([
            // Plain arrays (not the default `data`-wrapped collection): the
            // spec's response is { "results": [...], "marks": [...] }.
            'results' => StudentAssessmentResultResource::collection($timeline['results'])->resolve($request),
            // «Escala de rúbrica» (PA-088, ClickUp 1dfd3mc6exj): the level
            // results and the scales whose levels make the axis (empty
            // outside Primaria).
            'rubric_results' => $timeline['rubric_results'],
            'rubric_scales' => $timeline['rubric_scales'],
            // The school's «Mostrar la calificación numérica junto al nivel de
            // avance» (PA-094): switched off, the chart offers no «Nota de 1 a
            // 10» next to the rubric axis (Eitán, 03/12).
            'numeric_grade_shown' => $timeline['numeric_grade_shown'],
            'marks' => $timeline['marks'],
        ]);
    }
}
