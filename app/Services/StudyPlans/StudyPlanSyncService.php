<?php

namespace App\Services\StudyPlans;

use App\Constants\Status;
use App\Contracts\CmisApi;
use App\Exceptions\StudyPlanSyncException;
use App\Helpers\UserMessage;
use App\Models\Student;
use App\Models\Sync;
use App\Services\External\CmisNotFoundException;
use App\Services\External\CmisRequestException;
use App\Services\Syncs\SyncResultDetails;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Brings one study plan up to date with CMIS and, when its courses changed,
 * regenerates the JSON files of every student on that plan.
 *
 * Runs inside the request: a plan has at most a few hundred students and
 * each one takes a fraction of a second.
 */
class StudyPlanSyncService
{
    private const FAILED_CODES_SHOWN = 20;

    public function __construct(
        private readonly CmisApi $cmisApi,
        private readonly StudentStudyPlanStore $store,
        private readonly StudentStudyPlanService $studyPlans,
    ) {}

    public function sync(int $curriculumId, int $studyPlanId, string $actor): Sync
    {
        $lock = Cache::lock("study-plan-sync:{$studyPlanId}", 900);

        if (! $lock->get()) {
            throw new StudyPlanSyncException(__('errors.sync.study_plan_running'));
        }

        try {
            return $this->run($curriculumId, $studyPlanId, $actor);
        } finally {
            $lock->release();
        }
    }

    private function run(int $curriculumId, int $studyPlanId, string $actor): Sync
    {
        try {
            $planName = $this->planName($curriculumId, $studyPlanId);
        } catch (CmisNotFoundException) {
            // CMIS answers 404 for a curriculum it does not know.
            throw new StudyPlanSyncException(__('errors.sync.study_plan_not_in_curriculum'));
        } catch (CmisRequestException $exception) {
            // Keep a failed run in the history: CMIS was down, not the choice wrong.
            Sync::start(Sync::TYPE_STUDY_PLAN, $actor)->markAsFailed(
                UserMessage::from($exception, __('errors.sync.study_plan_cmis_failed')),
                $actor,
            );

            throw $exception;
        }

        // SyncResultDetails reads every line below back for the sync history.
        $target = [
            SyncResultDetails::CURRICULUM_PREFIX.$this->curriculumCode($curriculumId),
            SyncResultDetails::STUDY_PLAN_PREFIX.$planName,
        ];
        $sync = Sync::start(Sync::TYPE_STUDY_PLAN, $actor);

        try {
            $result = $this->store->syncFromCmis($studyPlanId);
            $lines = [
                ...$target,
                'รายวิชาในแผน: '.($result['courses_changed'] ? 'มีการเปลี่ยนแปลง' : 'เป็นปัจจุบันแล้ว'),
                'โครงสร้างหลักสูตร: '.($result['categories_changed'] ? 'มีการเปลี่ยนแปลง' : 'เป็นปัจจุบันแล้ว'),
            ];

            // The categories say which requirements count hours, which the
            // generated grade files carry, so a change there regenerates too.
            if (! $result['courses_changed'] && ! $result['categories_changed']) {
                $lines[] = 'ไม่ต้องอัปเดตข้อมูลนิสิต';

                return $sync->markAsCompleted(0, 0, 0, 0, $actor, Status::SUCCESS, implode("\n", $lines))
                    ->setAttribute('plan_changed', false);
            }

            [$updated, $failedCodes] = $this->regenerateStudents($studyPlanId, $result['courses']);
            $lines[] = 'อัปเดตข้อมูลนิสิต: '.number_format($updated).' คน';

            if ($failedCodes !== []) {
                $shown = array_slice($failedCodes, 0, self::FAILED_CODES_SHOWN);
                $more = count($failedCodes) - count($shown);
                $lines[] = 'อัปเดตไม่สำเร็จ: '.number_format(count($failedCodes)).' คน ('
                    .implode(', ', $shown)
                    .($more > 0 ? " และอีก {$more} คน" : '')
                    .')';
            }

            $status = match (true) {
                $failedCodes === [] => Status::SUCCESS,
                $updated === 0 => Status::FAILED,
                default => Status::PARTIAL_SUCCESS,
            };

            return $sync->markAsCompleted(0, $updated, 0, count($failedCodes), $actor, $status, implode("\n", $lines))
                ->setAttribute('plan_changed', true);
        } catch (Throwable $exception) {
            try {
                $reason = UserMessage::from($exception, __('errors.sync.unexpected'));
                $sync->markAsFailed(implode("\n", [...$target, $reason]), $actor);
            } catch (Throwable) {
                // Keep the CMIS or storage error for the API response.
            }

            throw $exception;
        }
    }

    /**
     * Confirms the plan belongs to the curriculum and returns its Thai name.
     */
    private function planName(int $curriculumId, int $studyPlanId): string
    {
        foreach ($this->cmisApi->getCurriculumPlans($curriculumId) as $plan) {
            if (is_array($plan) && (int) ($plan['id'] ?? 0) === $studyPlanId) {
                $name = trim((string) ($plan['name_th'] ?? ''));

                return $name !== '' ? $name : "แผน {$studyPlanId}";
            }
        }

        throw new StudyPlanSyncException(__('errors.sync.study_plan_not_in_curriculum'));
    }

    /**
     * The code the curriculum is picked by. It only labels the history, so a
     * CMIS failure here falls back to the id instead of stopping the sync.
     */
    private function curriculumCode(int $curriculumId): string
    {
        try {
            foreach ($this->cmisApi->getCurriculums() as $curriculum) {
                if (is_array($curriculum) && (int) ($curriculum['id'] ?? 0) === $curriculumId) {
                    $code = is_string($curriculum['code'] ?? null) ? trim($curriculum['code']) : '';

                    return $code !== '' ? $code : "ID {$curriculumId}";
                }
            }
        } catch (CmisRequestException $exception) {
            report($exception);
        }

        return "ID {$curriculumId}";
    }

    /**
     * @return array{0: int, 1: list<string>} updated count and the codes that failed
     */
    private function regenerateStudents(int $studyPlanId, array $courses): array
    {
        // Each student is quick, but a large plan can outlast PHP's default limit.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $updated = 0;
        $failedCodes = [];

        Student::query()
            ->where('study_plan_id', $studyPlanId)
            ->select(['id', 'student_code', 'study_plan_id'])
            ->lazyById()
            ->each(function (Student $student) use ($courses, &$updated, &$failedCodes): void {
                try {
                    $this->studyPlans->saveAndRecalculate($student, $courses);
                    $updated++;
                } catch (Throwable $exception) {
                    report($exception);
                    $failedCodes[] = (string) $student->student_code;
                }
            });

        return [$updated, $failedCodes];
    }
}
