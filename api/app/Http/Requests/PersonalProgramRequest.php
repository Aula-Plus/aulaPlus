<?php

namespace App\Http\Requests;

use App\Enums\PersonalProgramType;
use App\Enums\Role;
use App\Models\PersonalProgramPart;
use App\Support\Tenancy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST, with `student_id`) or edit (PATCH) a PTP/PEI (screen 06,
 * ClickUp 1dfd3mc4bgc delivery 4). Authorization lives in the controller
 * (PersonalProgramPolicy), which needs the student or the program first.
 *
 * A teacher (the co-responsible one) edits the general texts and the parts,
 * never the type, the date, who is co-responsible nor the «Síntesis de la
 * situación» (prohibited for them, R5). `parts`, when sent, replaces every
 * part: one per subject.
 */
class PersonalProgramRequest extends FormRequest
{
    public const MAX_TEXT = 5000;

    public const MAX_PARTS = 30;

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
        $psychopedagogy = $this->user()?->hasRole(Role::Psychopedagogue->value) ?? false;
        $text = ['sometimes', 'nullable', 'string', 'max:'.self::MAX_TEXT];

        $rules = [
            'student_id' => $creating
                ? ['required', 'integer', Rule::exists('students', 'id')->where('school_id', $school)->whereNull('deleted_at')]
                : ['prohibited'],
            'participants' => $text,
            'strengths' => $text,
            'prioritized_objectives' => $text,
            'attendance_mode' => $text,
            'parts' => ['sometimes', 'array', 'max:'.self::MAX_PARTS],
            'parts.*' => ['array:subject_id,'.implode(',', PersonalProgramPart::TEXTS)],
            'parts.*.subject_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('subjects', 'id')->where('school_id', $school)->whereNull('deleted_at'),
            ],
        ];

        foreach (PersonalProgramPart::TEXTS as $field) {
            $rules["parts.*.{$field}"] = ['sometimes', 'nullable', 'string', 'max:'.self::MAX_TEXT];
        }

        if (! $creating && ! $psychopedagogy) {
            // The co-responsible teacher edits the content, nothing else
            // (creating is psychopedagogy's: the controller answers 403).
            return [
                ...$rules,
                'type' => ['prohibited'],
                'effective_from' => ['prohibited'],
                'co_teacher_id' => ['prohibited'],
                'situation_summary' => ['prohibited'],
            ];
        }

        return [
            ...$rules,
            'type' => [$required, 'string', Rule::in(PersonalProgramType::values())],
            'effective_from' => [$required, 'date_format:Y-m-d'],
            'co_teacher_id' => [
                $required, 'integer',
                Rule::exists('users', 'id')->where('school_id', $school),
            ],
            'situation_summary' => $text,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'co_teacher_id.required' => 'Elegí el docente que queda como corresponsable.',
            'parts.*.subject_id.distinct' => 'Cada materia va en una sola parte.',
            'situation_summary.prohibited' => 'La síntesis de la situación la escribe Psicopedagogía.',
        ];
    }
}
