<?php

namespace App\Services\Students;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AdvisorWarehouseSync
{
    public function __construct(private readonly AdvisorEducationWarehouse $education) {}

    public function requestUpdate(): string
    {
        return $this->call('POST');
    }

    public function status(): string
    {
        return $this->call('GET');
    }

    private function call(string $method): string
    {
        $url = trim((string) config('advisor_warehouse.sync_url'));
        $token = trim((string) config('advisor_warehouse.sync_token'));
        if (! config('database.connections.advisor_dw.host')) {
            return 'not_configured';
        }
        if ($url === '' || $token === '') {
            if (! $this->education->configured()) {
                return 'not_configured';
            }

            return $method === 'POST' ? $this->education->requestUpdate() : $this->education->status();
        }

        try {
            $response = Http::acceptJson()->withToken($token)
                ->withoutRedirecting()->connectTimeout(3)->timeout(8)->send($method, $url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Unable to contact the advisor warehouse sync service.', previous: $exception);
        }

        $status = $response->json('status');
        if (! $response->successful() || ! in_array($status, ['up_to_date', 'queued', 'running', 'completed', 'failed'], true)) {
            throw new RuntimeException('The advisor warehouse sync service returned an invalid result.');
        }

        return $status;
    }
}
