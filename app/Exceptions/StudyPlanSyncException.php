<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A study plan sync that was refused before it started; the message is
 * written for the user.
 */
class StudyPlanSyncException extends RuntimeException {}
