<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * OpenStreetMap has not answered, or not in full.
 */
final class MapFailed extends RuntimeException {}
