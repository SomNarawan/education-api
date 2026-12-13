<?php

namespace App\Services\Students\Import;

use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Enums\ListOfValueType;
use App\Services\ListOfValues\ListOfValueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Checks the curriculum and study plan chosen on the import form against the
 * same CMIS lists the form's drop-downs show, and returns the values to save
 * on each student from CMIS rather than from the request.
 */
class StudentImportSelection
{
    public function __construct(
        private readonly ListOfValueService $listOfValueService,
        private readonly CmisApi $cmisApi,
    ) {}

    /**
     * @return array{
     *     curriculum_code: string,
     *     study_plan_name_th: string,
     *     is_international: bool,
     *     curriculum: array{level: ?string, duration_years: ?int, start_year: ?int, end_year: ?int},
     * } start_year and end_year are C.E. years, as CMIS gives them
     *
     * @throws ValidationException when the curriculum is not offered, the plan is not one of its active plans, or the curriculum belongs to another department
     */
    public function resolve(int $curriculumId, int $studyPlanId, ?int $systemDepartmentId = null): array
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

        $curriculumCode = mb_substr(trim((string) $curriculum['name_th']), 0, 255);
        $details = $this->curriculumDetails($curriculumId);

        if ($systemDepartmentId !== null) {
            $this->assertCurriculumBelongsToDepartment($details, $curriculumCode, $systemDepartmentId);
        }

        return [
            'curriculum_code' => $curriculumCode,
            'study_plan_name_th' => mb_substr(trim((string) ($studyPlan['name_th'] ?? $studyPlan['name_en'] ?? '')), 0, 255),
            'is_international' => (bool) $curriculum['is_international'],
            'curriculum' => [
                'level' => is_string($details['level'] ?? null) ? $details['level'] : null,
                'duration_years' => $this->positiveInt($details['duration_years'] ?? null),
                'start_year' => $this->positiveInt($details['start_year'] ?? null),
                'end_year' => $this->positiveInt($details['end_year'] ?? null),
            ],
        ];
    }

    /**
     * The full CMIS record of the curriculum; empty when CMIS leaves it out.
     */
    private function curriculumDetails(int $curriculumId): array
    {
        $details = collect($this->cmisApi->getCurriculums())
            ->first(fn (mixed $item): bool => is_array($item) && (int) ($item['id'] ?? 0) === $curriculumId);

        return is_array($details) ? $details : [];
    }

    /**
     * CMIS names the curriculum's department; the system's departments are
     * matched to it by English or Thai name. A curriculum whose department is
     * none of the system's (a faculty-level programme) can go to any of them.
     */
    private function assertCurriculumBelongsToDepartment(array $details, string $curriculumCode, int $systemDepartmentId): void
    {
        $nameEn = $this->normalizedName($details['department_name_en'] ?? null);
        $nameTh = $this->normalizedName($details['department_name_th'] ?? null);

        if ($nameEn === '' && $nameTh === '') {
            return;
        }

        $matchingIds = DB::table('system_departments')
            ->where('status', Status::ACTIVE)
            ->get(['id', 'en_name', 'th_name'])
            ->filter(fn (object $department): bool => ($nameEn !== '' && $this->normalizedName($department->en_name) === $nameEn)
                || ($nameTh !== '' && $this->normalizedName($department->th_name) === $nameTh))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id);

        if ($matchingIds->isEmpty() || $matchingIds->contains($systemDepartmentId)) {
            return;
        }

        throw ValidationException::withMessages([
            'system_department_id' => __('errors.import.student_department_mismatch', [
                'curriculum' => $curriculumCode,
                'department' => trim((string) ($details['department_name_th'] ?? $details['department_name_en'])),
            ]),
        ]);
    }

    private function normalizedName(mixed $name): string
    {
        return is_string($name) ? mb_strtolower(preg_replace('/\s+/u', ' ', trim($name))) : '';
    }

    private function positiveInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
