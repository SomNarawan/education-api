<?php

namespace App\Services\AcademicCalendars;

use App\Helpers\UserMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

class AcademicCalendarProviderService
{
    public function getAcademicCalendar(int $academicYear): array
    {
        $url = $this->url();

        try {
            $response = Http::withOptions([
                'verify' => (bool) config('services.office_ku.verify_ssl', true),
            ])
                ->acceptJson()
                ->timeout(max(
                    1,
                    (int) config('services.office_ku.timeout', 30)
                ))
                ->get($url, [
                    'academicYear' => $academicYear,
                ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException(UserMessage::external('academic_calendar', 'unreachable'), previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(UserMessage::external('academic_calendar', 'request_failed', $response->status()));
        }

        $data = $response->json('data');

        if (
            ! is_array($data) ||
            ! isset($data['academicYear']) ||
            ! isset($data['terms']) ||
            ! is_array($data['terms'])
        ) {
            throw new UnexpectedValueException(UserMessage::external('academic_calendar', 'invalid_response'));
        }

        if ((int) $data['academicYear'] !== $academicYear) {
            throw new UnexpectedValueException(__('errors.sync.calendar_year_mismatch', [
                'returned' => (int) $data['academicYear'] + 543,
                'requested' => $academicYear + 543,
            ]));
        }

        return [
            ...$data,
            'academicYear' => $academicYear,
            'availableAcademicYears' => array_values(array_map(
                'intval',
                is_array($data['availableAcademicYears'] ?? null)
                    ? $data['availableAcademicYears']
                    : [$academicYear]
            )),
            'terms' => array_values($data['terms']),
        ];
    }

    private function url(): string
    {
        $baseUrl = config('services.office_ku.url');
        $endpoint = config('services.academic_calendar_api.endpoint');

        if (
            ! is_string($baseUrl) ||
            ! is_string($endpoint) ||
            $baseUrl === '' ||
            $endpoint === ''
        ) {
            throw new RuntimeException(UserMessage::external('academic_calendar', 'not_configured'));
        }

        return rtrim($baseUrl, '/').'/'.ltrim($endpoint, '/');
    }
}
