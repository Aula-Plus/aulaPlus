<?php

namespace App\Services\AiEval;

use App\Models\Group;
use App\Models\School;
use App\Models\Subject;
use App\Models\Unit;
use App\Models\User;

/**
 * The fictitious school the 14 evaluation cases run in (EvalSchoolBuilder).
 * Keys are the ones the case catalog uses (resources/ai-eval/cases.php).
 */
final readonly class EvalSchool
{
    /**
     * @param  array<string, Group>  $groups  group key => group
     * @param  array<string, Subject>  $subjects  "group.subject" => subject
     * @param  array<string, Unit>  $units  unit key => unit
     */
    public function __construct(
        public School $school,
        public User $teacher,
        public array $groups,
        public array $subjects,
        public array $units,
    ) {}
}
