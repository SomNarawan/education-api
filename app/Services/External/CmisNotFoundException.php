<?php

namespace App\Services\External;

use RuntimeException;

/**
 * CMIS answered 404: the curriculum or study plan asked for does not exist.
 */
class CmisNotFoundException extends RuntimeException {}
