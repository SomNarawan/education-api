<?php

namespace App\Services\External;

use App\Contracts\CmisApi;
use App\Helpers\UserMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CmisService implements CmisApi
{
    public function getCurriculums(): array
    {
        return $this->get('curriculums', [])['data'];
    }

    public function getCurriculumCategories(int $studyPlanId): array
    {
        return $this->get('curriculum_categories', [
            'study_plan_id' => $studyPlanId,
        ]);
    }

    public function getCurriculumPlanCourses(int $studyPlanId): array
    {
        $payload = $this->request('curriculum_plan_courses', [
            'study_plan_id' => $studyPlanId,
        ]);

        if (array_is_list($payload)) {
            return $payload;
        }

        if (isset($payload['data']) && is_array($payload['data'])) {
            return $payload['data'];
        }

        throw new CmisRequestException(UserMessage::external('cmis', 'invalid_response'));
    }

    public function getCurriculumPlans(int $curriculumId): array
    {
        return $this->get('curriculum_plans', [
            'curriculums_id' => $curriculumId,
        ])['data'];
    }

    public function getCurriculumPersonnel(int $curriculumId): array
    {
        return $this->get('curriculum_personnel', [
            'curriculum_id' => $curriculumId,
        ])['data'];
    }

    private function get(string $endpointKey, array $query): array
    {
        $payload = $this->request($endpointKey, $query);

        if (! array_key_exists('data', $payload)
            || ! is_array($payload['data'])
            || (array_key_exists('meta', $payload) && ! is_array($payload['meta']))) {
            throw new CmisRequestException(UserMessage::external('cmis', 'invalid_response'));
        }

        return $payload;
    }

    private function request(string $endpointKey, array $query): array
    {
        try {
            $response = Http::withOptions([
                'verify' => (bool) config('cmis.verify_ssl', true),
            ])->acceptJson()
                ->timeout((int) config('cmis.timeout', 15))
                ->get($this->apiUrl($endpointKey), $query);
        } catch (ConnectionException $exception) {
            throw new CmisRequestException(UserMessage::external('cmis', 'unreachable'), previous: $exception);
        }

        if ($response->notFound()) {
            throw new CmisNotFoundException(UserMessage::external('cmis', 'request_failed', 404));
        }

        if (! $response->successful()) {
            throw new CmisRequestException(UserMessage::external('cmis', 'request_failed', $response->status()));
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new CmisRequestException(UserMessage::external('cmis', 'invalid_response'));
        }

        return $payload;
    }

    private function apiUrl(string $endpointKey): string
    {
        $baseUrl = config('cmis.url');
        $basePath = config('cmis.base_path');
        $endpoint = config('cmis.endpoints.'.$endpointKey);

        if (! is_string($baseUrl) || ! is_string($basePath) || ! is_string($endpoint)
            || $baseUrl === '' || $endpoint === '') {
            throw new RuntimeException(UserMessage::external('cmis', 'not_configured'));
        }

        return implode('/', array_filter([
            rtrim($baseUrl, '/'),
            trim($basePath, '/'),
            ltrim($endpoint, '/'),
        ], fn (string $part) => $part !== ''));
    }
}
