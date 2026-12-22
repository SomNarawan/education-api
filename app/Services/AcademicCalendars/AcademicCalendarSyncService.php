<?php

namespace App\Services\AcademicCalendars;

use App\Helpers\UserMessage;
use App\Models\Sync;
use App\Services\Syncs\SyncResultSummary;
use Throwable;

class AcademicCalendarSyncService
{
    public function __construct(
        private readonly AcademicCalendarProviderService $providerService,
        private readonly AcademicCalendarJsonStore $calendarStore,
        private readonly SyncResultSummary $resultSummary,
    ) {}

    /**
     * @param  array<int, int>  $academicYears
     */
    public function sync(array $academicYears, string $actor): Sync
    {
        $sync = Sync::start(Sync::TYPE_ACADEMIC_CALENDAR, $actor);

        try {
            $payloads = [];

            foreach ($academicYears as $academicYear) {
                $payloads[$academicYear] = $this->providerService
                    ->getAcademicCalendar($academicYear);
            }

            $counts = [
                'inserted' => 0,
                'updated' => 0,
                'skipped' => 0,
            ];
            $academicYearResults = [];

            foreach ($payloads as $academicYear => $payload) {
                if (($payload['terms'] ?? []) === []) {
                    $counts['skipped']++;
                    $academicYearResults[] = $this->yearResult(
                        $academicYear,
                        'no_data',
                    );

                    continue;
                }

                $existingPayload = $this->calendarStore->get($academicYear);

                if ($existingPayload === $payload) {
                    $counts['skipped']++;
                    $academicYearResults[] = $this->yearResult(
                        $academicYear,
                        'skipped',
                    );

                    continue;
                }

                $this->calendarStore->put($academicYear, $payload);
                $status = $existingPayload === null ? 'inserted' : 'updated';
                $counts[$status]++;
                $academicYearResults[] = $this->yearResult(
                    $academicYear,
                    $status,
                );
            }

            $result = $this->resultSummary->academicCalendars(
                $academicYearResults
            );
            $sync = $sync->markAsCompleted(
                $counts['inserted'],
                $counts['updated'],
                0,
                $counts['skipped'],
                $actor,
                $result['status'],
                $result['error_message'],
            );
            $sync->setAttribute('academic_year_results', $academicYearResults);

            return $sync;
        } catch (Throwable $exception) {
            try {
                $sync->markAsFailed(UserMessage::from($exception, __('errors.sync.unexpected')), $actor);
            } catch (Throwable) {
                // Keep the provider or persistence error for the API response.
            }

            throw $exception;
        }
    }

    private function yearResult(
        int $academicYear,
        string $status,
    ): array {
        return [
            'academic_year' => $academicYear,
            'academic_year_be' => $academicYear + 543,
            'status' => $status,
        ];
    }
}
