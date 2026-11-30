<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\ClassSession;
use App\Services\Calendar\Follows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «Seguir» a class or an assessment (screen 21, PA-124, ClickUp 1dfd3mc56kp
 * entrega 2): it is added to the caller's own calendar. Only what the caller
 * can already see (`follow` = `view` on its policy); another school's class
 * or assessment does not exist for them (404 from the school scope).
 */
class CalendarFollowController extends Controller
{
    public function __construct(protected Follows $follows) {}

    public function followClass(Request $request, ClassSession $classSession): JsonResponse
    {
        $this->authorize('follow', $classSession);
        $this->follows->follow($request->user(), $classSession);

        return response()->json(['data' => ['followed' => true]]);
    }

    public function unfollowClass(Request $request, ClassSession $classSession): JsonResponse
    {
        $this->authorize('follow', $classSession);
        $this->follows->unfollow($request->user(), $classSession);

        return response()->json(['data' => ['followed' => false]]);
    }

    public function followAssessment(Request $request, Assessment $assessment): JsonResponse
    {
        $this->authorize('follow', $assessment);
        $this->follows->follow($request->user(), $assessment);

        return response()->json(['data' => ['followed' => true]]);
    }

    public function unfollowAssessment(Request $request, Assessment $assessment): JsonResponse
    {
        $this->authorize('follow', $assessment);
        $this->follows->unfollow($request->user(), $assessment);

        return response()->json(['data' => ['followed' => false]]);
    }
}
