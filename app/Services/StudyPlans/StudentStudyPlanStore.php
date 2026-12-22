<?php

namespace App\Services\StudyPlans;

use App\Contracts\CmisApi;
use App\Exceptions\StudyPlanSyncException;
use App\Exceptions\StudyPlanUnavailableException;
use App\Services\Storage\LocalJsonFileStore;
use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class StudentStudyPlanStore
{
    private const DIRECTORY = 'data/study_plans';

    public function __construct(
        private readonly LocalJsonFileStore $jsonFiles,
        private readonly CmisApi $cmisApi,
        private readonly StudyPlanPayload $studyPlanPayload,
    ) {}

    public function getCourses(int $studyPlanId): ?array
    {
        if ($studyPlanId < 1) {
            return null;
        }

        return $this->withLock($studyPlanId, fn (string $directory) => $this->jsonFiles->read("{$directory}/courses.json"));
    }

    /**
     * Ids of the plan's curriculum structure nodes whose requirement is
     * counted in hours (such as the training hours) rather than credits.
     * Reads the stored categories only and never calls CMIS.
     *
     * @return list<int>
     */
    public function hourRequirementNodeIds(int $studyPlanId): array
    {
        if ($studyPlanId < 1) {
            return [];
        }

        $categories = $this->withLock(
            $studyPlanId,
            fn (string $directory) => $this->jsonFiles->read("{$directory}/categories.json"),
        );
        $ids = [];
        $collect = function (array $nodes) use (&$collect, &$ids): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }

                if (($node['requirement_unit'] ?? null) === 'hours' && isset($node['id'])) {
                    $ids[] = (int) $node['id'];
                }

                $collect(is_array($node['children'] ?? null) ? $node['children'] : []);
            }
        };
        $collect(is_array($categories['data'] ?? null) ? $categories['data'] : []);

        return $ids;
    }

    public function courses(int $studyPlanId): array
    {
        return $this->remember($studyPlanId, 'courses', fn () => $this->fetchCourses($studyPlanId));
    }

    /**
     * The plan's courses as CMIS has them now, or the stored ones while CMIS
     * fails or returns an empty plan.
     *
     * @throws StudyPlanUnavailableException when neither can be read
     */
    public function latestCourses(int $studyPlanId): array
    {
        return $this->withLock($studyPlanId, function (string $directory) use ($studyPlanId): array {
            $path = "{$directory}/courses.json";

            try {
                $courses = $this->fetchNonEmptyCourses($studyPlanId);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->jsonFiles->read($path)
                    ?? throw new StudyPlanUnavailableException(
                        __('errors.student.study_plan_unavailable'),
                        previous: $exception,
                    );
            }

            $this->jsonFiles->write($path, $courses);

            return $courses;
        });
    }

    public function categories(int $studyPlanId): array
    {
        return $this->remember($studyPlanId, 'categories', fn () => $this->cmisApi->getCurriculumCategories($studyPlanId));
    }

    public function refreshForGradeImport(int $studyPlanId): array
    {
        return $this->withLock($studyPlanId, function (string $directory) use ($studyPlanId): array {
            $courses = $this->fetchCourses($studyPlanId);

            try {
                $categories = $this->cmisApi->getCurriculumCategories($studyPlanId);
            } catch (RuntimeException $exception) {
                throw new RuntimeException(__('errors.sync.curriculum_structure_failed', ['study_plan_id' => $studyPlanId]), previous: $exception);
            }

            $this->jsonFiles->write("{$directory}/categories.json", $categories);
            $this->jsonFiles->write("{$directory}/courses.json", $courses);

            return $courses;
        });
    }

    /**
     * Fetches the plan's courses and curriculum structure from CMIS and
     * rewrites each stored file only when its content changed.
     *
     * @return array{courses: array, courses_changed: bool, categories_changed: bool}
     */
    public function syncFromCmis(int $studyPlanId): array
    {
        return $this->withLock($studyPlanId, function (string $directory) use ($studyPlanId): array {
            $courses = $this->fetchNonEmptyCourses($studyPlanId);

            try {
                $categories = $this->cmisApi->getCurriculumCategories($studyPlanId);
            } catch (RuntimeException $exception) {
                throw new RuntimeException(__('errors.sync.curriculum_structure_failed', ['study_plan_id' => $studyPlanId]), previous: $exception);
            }

            $coursesChanged = $this->writeIfChanged("{$directory}/courses.json", $courses);
            $categoriesChanged = $this->writeIfChanged("{$directory}/categories.json", $categories);

            return [
                'courses' => $courses,
                'courses_changed' => $coursesChanged,
                'categories_changed' => $categoriesChanged,
            ];
        });
    }

    public function getLegacyCourses(string $studentCode): ?array
    {
        $studentCode = trim($studentCode);

        return ctype_digit($studentCode)
            ? $this->jsonFiles->read("data/study_plan/{$studentCode}.json")
            : null;
    }

    private function remember(int $studyPlanId, string $section, Closure $load): array
    {
        return $this->withLock($studyPlanId, function (string $directory) use ($section, $load): array {
            $path = "{$directory}/{$section}.json";
            $cached = $this->jsonFiles->read($path);
            if ($cached !== null) {
                return $cached;
            }

            $payload = $load();
            $this->jsonFiles->write($path, $payload);

            return $payload;
        });
    }

    private function writeIfChanged(string $path, array $payload): bool
    {
        // Compared as JSON: a stored 140.0 reads back as 140, which is the
        // same value but would fail a strict array comparison.
        if (json_encode($this->jsonFiles->read($path)) === json_encode($payload)) {
            return false;
        }

        $this->jsonFiles->write($path, $payload);

        return true;
    }

    private function fetchCourses(int $studyPlanId): array
    {
        $payload = $this->cmisApi->getCurriculumPlanCourses($studyPlanId);
        $this->studyPlanPayload->coursesAndTotalCredits($payload, $studyPlanId);

        return $payload;
    }

    /**
     * A plan with no courses is CMIS mid-edit or failing: storing it would
     * wipe the remaining courses of every student on the plan.
     */
    private function fetchNonEmptyCourses(int $studyPlanId): array
    {
        $courses = $this->fetchCourses($studyPlanId);

        if ($this->studyPlanPayload->coursesAndTotalCredits($courses, $studyPlanId)[0] === []) {
            throw new StudyPlanSyncException(__('errors.sync.study_plan_empty'));
        }

        return $courses;
    }

    private function withLock(int $studyPlanId, Closure $callback): mixed
    {
        if ($studyPlanId < 1) {
            throw new RuntimeException('Student study plan is missing');
        }

        $timeout = max(1, (int) config('cmis.timeout', 15)) * 2;
        $directory = self::DIRECTORY."/{$studyPlanId}";

        return Cache::store('file')->lock("study-plan:{$studyPlanId}", $timeout + 10)
            ->block($timeout + 5, fn () => $callback($directory));
    }
}
