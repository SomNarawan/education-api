<?php

namespace App\Helpers;

use PDOException;
use Throwable;

/**
 * Picks what a user may read out of an exception. The messages this app
 * writes for users are Thai (from lang/th); anything else (PHP, the
 * framework, an HTTP client) is technical and belongs in the log only.
 */
class UserMessage
{
    public static function from(Throwable $exception, string $fallback): string
    {
        $message = trim($exception->getMessage());

        // A database error quotes the values it was given, Thai ones too.
        return ! $exception instanceof PDOException && self::isForUsers($message)
            ? $message
            : $fallback;
    }

    /**
     * Why another system gave no data.
     *
     * @param  string  $system  a key of errors.external.systems
     * @param  string  $reason  a key of errors.external
     */
    public static function external(string $system, string $reason, ?int $status = null): string
    {
        return trim(__("errors.external.{$reason}", [
            'system' => __("errors.external.systems.{$system}"),
            'status' => $status,
        ]));
    }

    public static function isForUsers(string $message): bool
    {
        return preg_match('/\p{Thai}/u', $message) === 1;
    }
}
