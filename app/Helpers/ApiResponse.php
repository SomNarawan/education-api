<?php

namespace App\Helpers;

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

        return response()->json($body + [
            'message' => $message,
            'errors' => $errors,
        ], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
