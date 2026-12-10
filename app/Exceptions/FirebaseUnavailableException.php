<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Firebase could not be reached just now. A sign-in falls back to the
 * password kept here; anything that must write to Firebase asks the customer
 * to try again.
 */
class FirebaseUnavailableException extends RuntimeException {}
