<?php

namespace App\Http\Controllers;

use App\Models\Crossing;
use App\Models\Student;
use App\Services\Indicators\IndicatorData;
use App\Services\Indicators\IndicatorViews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /students/{student}/indicators — the «Cruces» tab of the student file
 * (screen 04 P04-CRU-01/02; ClickUp 1dfd3mc4bgp, second delivery): the
 * school's indicators for this student, each as the school chose to show it,
 * and the readings that hold with the rule that held.
 *
 * StudentPolicy::view opens the endpoint (a teacher only for their own
 * students); then each field is decided per viewer (IndicatorViews):
 * indicators by IndicatorPolicy::viewResults («+ Docentes» for a teacher),
 * readings by CrossingPolicy::viewReadings — `crossings` is null for a
 * teacher, never an empty list that hides a check. The AI takes no part.
 */
class StudentIndicatorController extends Controller
{
    public function show(Request $request, Student $student): JsonResponse
    {
        $this->authorize('view', $student);

        $user = $request->user();
        $views = new IndicatorViews(app(IndicatorData::class));

        return response()->json(['data' => [
            'indicators' => $views->forStudent($student, $user),
            'crossings' => $user->can('viewReadings', Crossing::class)
                ? $views->crossingsForStudent($student)
                : null,
        ]]);
    }
}
