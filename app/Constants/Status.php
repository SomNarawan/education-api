<?php

namespace App\Constants;

final class Status
{
    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const STUDYING = 'กำลังศึกษา';

    public const GRADUATED = 'จบการศึกษา';

    public const RETIRED = 'พ้นสภาพนิสิต';

    public const RUNNING = 'running';

    public const SUCCESS = 'success';

    public const PARTIAL_SUCCESS = 'partial_success';

    /** Waiting in the queue for a worker. */
    public const QUEUED = 'queued';

    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const FAILED = 'failed';

    public static function activeStatuses(): array
    {
        return [
            self::ACTIVE,
            self::INACTIVE,
        ];
    }

    public static function syncStatuses(): array
    {
        return [
            self::RUNNING,
            self::SUCCESS,
            self::PARTIAL_SUCCESS,
            self::FAILED,
        ];
    }
}
