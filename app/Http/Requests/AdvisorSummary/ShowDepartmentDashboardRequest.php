<?php

namespace App\Http\Requests\AdvisorSummary;

/** The filters of the department dashboard, on top of the advisor filter. */
class ShowDepartmentDashboardRequest extends ShowAdvisorSummaryRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'calendar' => ['sometimes', 'nullable', 'in:thai,international,unknown'],
            'curriculum_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            // A past term to look back at; without it the latest data is shown.
            'academic_year' => ['required_with:semester', 'integer', 'between:2000,2100'],
            'semester' => ['required_with:academic_year', 'integer', 'between:1,3'],
        ];
    }
}
