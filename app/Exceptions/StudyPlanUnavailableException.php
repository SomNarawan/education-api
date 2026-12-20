<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A student's study plan is needed but cannot be read: none is set, or CMIS
 * failed and no copy is stored. The message is written for the user.
 */
class StudyPlanUnavailableException extends RuntimeException {}
