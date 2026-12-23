<?php

namespace App\Questions;

use RuntimeException;

/**
 * The model has not answered. It is not the same as "the listing does not say".
 */
final class ReadingFailed extends RuntimeException {}
