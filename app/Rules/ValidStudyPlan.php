<?php

namespace App\Rules;

use App\Contracts\CmisApi;
use App\Services\External\CmisNotFoundException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidStudyPlan implements ValidationRule
{
    private ?int $resolvedCurriculumId = null;

    public function __construct(
        private readonly CmisApi $cmisApi,
        private readonly ?int $curriculumId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $payload = $this->cmisApi->getCurriculumCategories((int) $value);
        } catch (CmisNotFoundException) {
            // CMIS answers 404 for a study plan it does not know.
            $fail(__('errors.validation.study_plan_invalid'));

            return;
        }

        $studyPlan = data_get($payload, 'meta.study_plan');
        $curriculumId = is_array($studyPlan)
            ? ($studyPlan['curriculum_id'] ?? data_get($payload, 'meta.curriculum.id'))
            : null;

        if (
            ! is_array($studyPlan)
            || ($this->curriculumId !== null
                && (int) $curriculumId !== $this->curriculumId)
        ) {
            $fail(__('errors.validation.study_plan_invalid'));

            return;
        }

        $this->resolvedCurriculumId = is_numeric($curriculumId) ? (int) $curriculumId : null;
    }

    /**
     * The curriculum of the study plan that passed, or null before then.
     */
    public function curriculumId(): ?int
    {
        return $this->resolvedCurriculumId;
    }
}
