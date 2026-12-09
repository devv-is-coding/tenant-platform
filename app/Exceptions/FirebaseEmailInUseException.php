<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Firebase already has a user with this email, so a new one cannot be made.
 * Its password is never overwritten: the customer signs in instead.
 */
class FirebaseEmailInUseException extends RuntimeException {}
