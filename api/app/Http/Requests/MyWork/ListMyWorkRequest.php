<?php

namespace App\Http\Requests\MyWork;

use App\Enums\AssessmentType;
use App\Enums\ClassSessionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters of «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv). Group
 * and subject must belong to the caller's school, so another school's id is a
 * 422 and never reaches a query. Who may list is decided in the controller
 * (ClassSessionPolicy::listOwn / AssessmentPolicy::listOwn).
 */
class ListMyWorkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $schoolId = $this->user()->school_id;

        return [
            'group_id' => ['sometimes', 'integer', Rule::exists('groups', 'id')->where('school_id', $schoolId)],
            'subject_id' => ['sometimes', 'integer', Rule::exists('subjects', 'id')->where('school_id', $schoolId)],
            // «Generación»: the group's grade (año de cursada).
            'school_grade_id' => ['sometimes', 'integer', Rule::exists('school_grades', 'id')],
            'status' => ['sometimes', Rule::enum(ClassSessionStatus::class)],
            'type' => ['sometimes', Rule::enum(AssessmentType::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
