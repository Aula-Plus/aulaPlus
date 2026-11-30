<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «Seguir» a class or an assessment (screen 21, PA-124, ClickUp 1dfd3mc56kp):
 * it is added to the follower's own calendar. Exactly one of
 * `class_session_id` / `assessment_id` is set. Following never widens access —
 * App\Services\Calendar\Follows re-checks the policy of what is followed.
 */
#[Fillable(['user_id', 'class_session_id', 'assessment_id'])]
class CalendarFollow extends Model
{
    use BelongsToSchool;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function classSession(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class);
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }
}
