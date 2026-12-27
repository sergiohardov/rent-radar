<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The person has blocked the bot or deleted their account: there is no one to write to.
 */
final class BotBlocked extends RuntimeException {}
