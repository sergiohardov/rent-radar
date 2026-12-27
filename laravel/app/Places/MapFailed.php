<?php

namespace App\Places;

use RuntimeException;

/**
 * OpenStreetMap has not answered, or not in full.
 */
final class MapFailed extends RuntimeException {}
