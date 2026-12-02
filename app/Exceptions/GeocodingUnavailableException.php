<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The geocoder could not answer just now: it is busy (one request a second
 * across the platform) or did not respond. Staff try again, or click the map.
 */
class GeocodingUnavailableException extends RuntimeException {}
