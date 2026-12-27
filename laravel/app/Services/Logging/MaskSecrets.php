<?php

namespace App\Services\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;

/**
 * Keys must not lie in logs, whatever library has put one into the text of an error: an address with
 * the token of the bot, a header with a key. The whole line is masked, with the trace of the exception.
 */
final class MaskSecrets
{
    /** What a secret looks like, and how much of it may stay */
    private const SECRETS = [
        // The token of a bot: its number is seen by everybody
        '/(?<!\d)(\d{6,}):[\w-]{30,}/' => '$1:***',
        '/\bsk-[\w-]{12,}/' => 'sk-***',
        '/\b(Bearer|X-Relay-Key:?)\s+[\w.~+\/=-]{12,}/i' => '$1 ***',
    ];

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        foreach ($monolog instanceof Monolog ? $monolog->getHandlers() : [] as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter(new class extends LineFormatter
                {
                    public function __construct()
                    {
                        // As Laravel makes it: with traces, and without empty brackets
                        parent::__construct(null, 'Y-m-d H:i:s', true, true, true);
                    }

                    public function format(LogRecord $record): string
                    {
                        return MaskSecrets::in(parent::format($record));
                    }
                });
            }
        }
    }

    public static function in(string $text): string
    {
        return (string) preg_replace(array_keys(self::SECRETS), array_values(self::SECRETS), $text);
    }
}
