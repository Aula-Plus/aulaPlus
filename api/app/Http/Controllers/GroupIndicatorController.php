<?php

namespace App\Http\Controllers;

use App\Models\Crossing;
use App\Models\Group;
use App\Services\Indicators\IndicatorData;
use App\Services\Indicators\IndicatorViews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /groups/{group}/indicators — «Indicadores del grupo» of the group
 * profile (screen 03 P03-CRU-02; ClickUp 1dfd3mc4bgp, second delivery): bars
 * per band and points without names, as the school chose. No name and no
 * order by score anywhere in the response.
 *
 * GroupPolicy::view opens the endpoint (a teacher only for their groups);
 * each indicator then follows IndicatorPolicy::viewResults («+ Docentes» for
 * a teacher). The crossings are only a count, and only for Psicopedagogía
 * and Dirección (CrossingPolicy::viewReadings): null for a teacher.
 */
class GroupIndicatorController extends Controller
{
    public function show(Request $request, Group $group): JsonResponse
    {
        $this->authorize('view', $group);

        $user = $request->user();
        $views = new IndicatorViews(app(IndicatorData::class));

        return response()->json(['data' => [
            'school_year' => (int) $group->school_year,
            'indicators' => $views->forGroup($group, $user),
            'crossings' => $user->can('viewReadings', Crossing::class)
                ? $views->crossingCountsForGroup($group)
                : null,
        ]]);
    }
}
