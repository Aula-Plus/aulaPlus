<?php

namespace App\Http\Requests;

use App\Enums\AssessmentType;
use App\Enums\IndicatorSourceType;
use App\Enums\SubjectGradeRule;
use App\Http\Requests\Concerns\ValidatesSubjectGrades;
use App\Models\Indicator;
use App\Services\Indicators\IndicatorData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * «Gráfico de cruces» (P30-GRA-02): one datum per axis and a group or the
 * whole school. Only Psicopedagogía and Dirección (IndicatorPolicy::viewAny).
 *
 * A subject axis also says which of its grades it reads (`x_grades` /
 * `y_grades`: `{rule, category}`, the same five rules as an indicator —
 * SubjectGradeRule; every grade when left out). Only a subject takes it.
 */
class IndicatorChartRequest extends FormRequest
{
    use ValidatesSubjectGrades;

    public function authorize(): bool
    {
        return $this->user()->can('viewAny', Indicator::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $types = Rule::in(IndicatorSourceType::indicatorInputValues());

        return [
            'x_type' => ['required', 'string', $types],
            'x_id' => ['required', 'integer'],
            'y_type' => ['required', 'string', $types],
            'y_id' => ['required', 'integer'],
            'x_grades' => ['sometimes', 'nullable', 'array:rule,category'],
            'x_grades.rule' => ['sometimes', 'string', Rule::enum(SubjectGradeRule::class)],
            'x_grades.category' => ['sometimes', 'nullable', 'string', Rule::enum(AssessmentType::class)],
            'y_grades' => ['sometimes', 'nullable', 'array:rule,category'],
            'y_grades.rule' => ['sometimes', 'string', Rule::enum(SubjectGradeRule::class)],
            'y_grades.category' => ['sometimes', 'nullable', 'string', Rule::enum(AssessmentType::class)],
            'group_id' => ['nullable', 'integer', Rule::exists('groups', 'id')->where('school_id', $this->user()->school_id)],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = app(IndicatorData::class);

            foreach (['x', 'y'] as $axis) {
                if (! $data->exists((string) $this->input("{$axis}_type"), (int) $this->input("{$axis}_id"))) {
                    $validator->errors()->add("{$axis}_id", 'The datum does not exist.');
                }

                $grades = $this->input("{$axis}_grades");
                $this->validateSubjectGrades($validator, $axis, [
                    'type' => (string) $this->input("{$axis}_type"),
                    // A category sent empty from the query string means none.
                    'grades' => is_array($grades) ? [...$grades, 'category' => ($grades['category'] ?? null) ?: null] : null,
                ], "{$axis}_grades");
            }
        }];
    }
}
