<?php

namespace App\Helpers;

use App\Http\Middleware\AssignRequestId;
use Symfony\Component\HttpFoundation\Response;

class ApiResponse
{
    public static function success($data = null, ?string $message = null, ?int $status = null)
    {
        $message ??= __('success.default');
        $status ??= Response::HTTP_OK;

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * $code is a machine-readable reason for clients, e.g. PORTAL_SESSION_ENDED.
     */
    public static function error(?string $message = null, ?int $status = null, $errors = null, ?string $code = null)
    {
        $message ??= __('errors.internal_server');
        $status ??= Response::HTTP_INTERNAL_SERVER_ERROR;

        $body = ['success' => false];

        if ($code !== null) {
            $body['code'] = $code;
        }

        $body += [
            'message' => $message,
            'errors' => $errors,
        ];

        // A server fault: give the client the id that tags this request's
        // log lines, so whoever reports it can quote it.
        $requestId = request()->attributes->get(AssignRequestId::ATTRIBUTE);

        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR && $requestId !== null) {
            $body['request_id'] = $requestId;
        }

        return response()->json($body, $status, [], JSON_UNESCAPED_UNICODE);
    }
}
