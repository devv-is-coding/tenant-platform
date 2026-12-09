<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A Firebase or Google ID token that did not verify: forged, expired, revoked
 * or issued for another project.
 */
class InvalidFirebaseTokenException extends RuntimeException {}
