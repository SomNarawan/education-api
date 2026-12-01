<?php

namespace App\Services\StudyPlans;

use App\Models\Student;
use App\Services\Grades\StudentGradeJsonGenerator;

class StudentStudyPlanService
{
    public function __construct(
        private readonly StudentGradeJsonGenerator $gradeGenerator,
        private readonly StudentStudyPlanStore $store,
    ) {}

    public function fetch(int $studyPlanId): array
    {
        $courses = $this->store->courses($studyPlanId);
        $this->store->categories($studyPlanId);

        return $courses;
    }

    public function save(Student $student, array $studyPlan): void
    {
        $this->gradeGenerator->initializeEnrollments(
            (int) $student->id,
            $studyPlan,
            (int) $student->study_plan_id,
        );
    }

    public function saveAndRecalculate(Student $student, array $studyPlan): void
    {
        $studentId = (int) $student->id;

        $recalculated = $this->gradeGenerator->recalculate(
            $studentId,
            $studyPlan,
            (int) $student->study_plan_id,
        );

        if (! $recalculated) {
            $this->gradeGenerator->initializeEnrollments(
                $studentId,
                $studyPlan,
                (int) $student->study_plan_id,
            );
        }
    }
}
