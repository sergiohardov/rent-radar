<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A button under an old message, or a made up one: what it is about is gone or belongs to
 * somebody else. The message is shown to the person, see routes/telegram.php.
 */
final class OutdatedButton extends RuntimeException {}
