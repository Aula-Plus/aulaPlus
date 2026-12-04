<?php

namespace App\Services\AnnualPlans;

use App\Models\Accommodation;
use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The «A mano» panel's «Ajustes del grupo, por tipo» (screen 13, and screen
 * 12 since PA-118): the effective accommodations of a group, by type, with
 * the students of each type for «Ver el detalle por alumno».
 *
 * Only what the viewer already sees in each student file is listed
 * (Accommodation::scopeVisibleTo: a teacher gets the general ones and those
 * of the subjects they teach in the group). Field-level minimum (rule 11):
 * the adjustment's name and category and the student's name — never its
 * description, barrier, origin report or diagnosis.
 */
class GroupAccommodationsByType
{
    /**
     * @return list<array{type: string, category: string|null, student_count: int, students: list<array{id: int, full_name: string|null}>}>
     */
    public function for(?Group $group, User $viewer): array
    {
        $students = $group?->students()->get(['students.id', 'students.full_name'])->keyBy('id') ?? collect();

        return Accommodation::query()
            ->visibleTo($viewer)
            ->effective()
            ->whereIn('accommodations.student_id', $students->keys())
            ->orderBy('accommodations.id')
            ->get(['accommodations.id', 'accommodations.student_id', 'accommodations.type', 'accommodations.category'])
            ->groupBy('type')
            ->map(fn (Collection $byType, string $type): array => [
                'type' => $type,
                'category' => $byType->first()->category?->value,
                'student_count' => $byType->pluck('student_id')->unique()->count(),
                'students' => $byType->pluck('student_id')->unique()
                    ->map(fn (int $id) => ['id' => $id, 'full_name' => $students->get($id)?->full_name])
                    ->sortBy('full_name')
                    ->values()->all(),
            ])
            ->sortBy('type')
            ->values()
            ->all();
    }
}
