<?php

namespace App\Services\External;

use RuntimeException;

/**
 * CMIS could not be reached, refused the request or answered with something
 * unusable.
 */
class CmisRequestException extends RuntimeException {}
