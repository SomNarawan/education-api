<?php

namespace App\Services\Students\Import;

use App\Enums\ListOfValueType;
use App\Services\ListOfValues\ListOfValueService;
use Illuminate\Validation\ValidationException;

/**
 * Checks the curriculum and study plan chosen on the import form against the
 * same CMIS lists the form's drop-downs show, and returns the values to save
 * on each student from CMIS rather than from the request.
 */
class StudentImportSelection
{
    public function __construct(private readonly ListOfValueService $listOfValueService) {}

    /**
     * @return array{curriculum_code: string, study_plan_name_th: string, is_international: bool}
     *
     * @throws ValidationException when the curriculum is not offered or the plan is not one of its active plans
     */
    public function resolve(int $curriculumId, int $studyPlanId): array
    {
        // The curriculum options carry the CMIS curriculum code as their name.
        $curriculum = $this->listOfValueService
            ->get(ListOfValueType::Curriculums)
            ->first(fn (array $option): bool => $option['id'] === $curriculumId);

        if ($curriculum === null) {
            throw ValidationException::withMessages([
                'curriculum_id' => __('errors.import.student_curriculum_unavailable'),
            ]);
        }

        $studyPlan = $this->listOfValueService
            ->get(ListOfValueType::StudyPlans, ['curriculum_id' => $curriculumId])
            ->first(fn (array $option): bool => $option['id'] === $studyPlanId);

        if ($studyPlan === null) {
            throw ValidationException::withMessages([
                'study_plan_id' => __('errors.import.student_study_plan_unavailable'),
            ]);
        }

        return [
            'curriculum_code' => mb_substr(trim((string) $curriculum['name_th']), 0, 255),
            'study_plan_name_th' => mb_substr(trim((string) ($studyPlan['name_th'] ?? $studyPlan['name_en'] ?? '')), 0, 255),
            'is_international' => (bool) $curriculum['is_international'],
        ];
    }
}
