<?php

namespace App\Services\External;

use App\Helpers\UserMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PersonnelApiService
{
    public function getDepartments(): array
    {
        return $this->get('all_department');
    }

    public function getFaculties(): array
    {
        return $this->get('all_faculty');
    }

    /**
     * Active lecturers and support staff.
     *
     * @return list<array{nontri_id: string, full_name: string, department_id: int|null}>
     */
    public function getUsers(?int $timeout = null): array
    {
        return collect($this->get('all_user', $timeout))
            ->map(function (mixed $user): ?array {
                $nontriId = is_array($user) && is_scalar($user['nontri_id'] ?? null) ? trim((string) $user['nontri_id']) : '';
                $fullName = is_array($user) && is_scalar($user['full_name'] ?? null) ? trim((string) $user['full_name']) : '';

                if ($nontriId === '' || $fullName === '') {
                    return null;
                }

                $departmentId = $user['department_id'] ?? null;

                return [
                    'nontri_id' => $nontriId,
                    'full_name' => $fullName,
                    'department_id' => is_numeric($departmentId) ? (int) $departmentId : null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function get(string $endpointKey, ?int $timeout = null): array
    {
        $url = $this->getApiUrl(config("services.personnel_api.endpoints.{$endpointKey}"));

        try {
            $response = Http::withOptions([
                'verify' => (bool) config('services.office_ku.verify_ssl', true),
            ])
                ->timeout(max(
                    1,
                    $timeout ?? (int) config('services.office_ku.timeout', 30)
                ))
                ->get($url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException(UserMessage::external('personnel', 'unreachable'), previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(UserMessage::external('personnel', 'request_failed', $response->status()));
        }

        $data = $response->json();

        return $data['data'] ?? $data ?? [];
    }

    private function getApiUrl(mixed $endpoint): string
    {
        $baseUrl = config('services.office_ku.url');
        $basePath = config('services.personnel_api.base_path');

        if (! is_string($baseUrl) || ! is_string($basePath) || ! is_string($endpoint)
            || $baseUrl === '' || $basePath === '' || $endpoint === '') {
            throw new RuntimeException(UserMessage::external('personnel', 'not_configured'));
        }

        return implode('/', [
            rtrim($baseUrl, '/'),
            trim($basePath, '/'),
            ltrim($endpoint, '/'),
        ]);
    }
}
