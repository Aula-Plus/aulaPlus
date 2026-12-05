<?php

namespace App\Http\Requests;

use App\Enums\Weekday;
use App\Models\TherapeuticCompanion;
use App\Support\Tenancy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST, with `student_id`) or edit (PATCH) a therapeutic companion
 * record (screen 10 › Acompañantes). Authorization lives in the controller
 * (TherapeuticCompanionPolicy), which needs the student first.
 *
 * The companion's role for the student is `specifications` (ClickUp
 * 1dfd3mc4bge, delivery 2): one or more rows of subject (null = «Todas»),
 * moment and what the companion does. Required on create; on edit, when
 * sent, it replaces every row.
 */
class TherapeuticCompanionRequest extends FormRequest
{
    public const MAX_SPECIFICATIONS = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';
        $school = Tenancy::schoolId();

        return [
            'student_id' => $creating
                ? ['required', 'integer', Rule::exists('students', 'id')->where('school_id', $school)->whereNull('deleted_at')]
                : ['prohibited'],
            'name' => [$required, 'string', 'max:120'],
            'weekly_hours' => [$required, 'numeric', 'min:0.5', 'max:60', 'multiple_of:0.5'],
            'days' => [$required, 'array', 'min:1', 'max:6'],
            'days.*' => ['string', 'distinct', Rule::in(Weekday::values())],
            // The free-text «Rol del acompañante» became `specifications`.
            'role' => ['prohibited'],
            'specifications' => [$required, 'array', 'min:1', 'max:'.self::MAX_SPECIFICATIONS],
            'specifications.*' => ['array:subject_id,moment,activity'],
            'specifications.*.subject_id' => [
                'present', 'nullable', 'integer',
                Rule::exists('subjects', 'id')->where('school_id', $school)->whereNull('deleted_at'),
            ],
            'specifications.*.moment' => ['sometimes', 'nullable', 'string', 'max:160'],
            'specifications.*.activity' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'specifications.required' => 'Agregá al menos una fila: materia, momento y qué hace el acompañante.',
            'specifications.min' => 'Agregá al menos una fila: materia, momento y qué hace el acompañante.',
            'specifications.*.activity.required' => 'Indicá qué hace el acompañante.',
        ];
    }

    /**
     * The rows as they are stored, in the order they were sent.
     *
     * @return list<array{subject_id: int|null, moment: string|null, activity: string, position: int}>|null
     */
    public function specificationRows(): ?array
    {
        if (! $this->has('specifications')) {
            return null;
        }

        $rows = [];
        foreach (array_values($this->validated('specifications')) as $position => $row) {
            $moment = trim((string) ($row['moment'] ?? ''));
            $rows[] = [
                'subject_id' => isset($row['subject_id']) ? (int) $row['subject_id'] : null,
                'moment' => $moment === '' ? null : $moment,
                'activity' => trim((string) $row['activity']),
                'position' => $position,
            ];
        }

        return $rows;
    }

    /**
     * An ended companion is history: it is no longer edited.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $companion = $this->route('companion');
            if ($companion instanceof TherapeuticCompanion && ! $companion->isCurrent()) {
                $validator->errors()->add('ended_on', 'Este acompañante ya dejó de acompañar; queda solo en el historial.');
            }
        }];
    }
}
