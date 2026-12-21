<?php

namespace OpenEMR\Common\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Psr\Log\LogLevel;
use Stringable;

/**
 * Class SystemLogger logs information out to the syslog and is a compatible PSR3 logger.
 * Other loggers can be added  here as needed.  We essentially decorate around the Monolog library
 * but it allows us to remove Monolog if needed in the future, or add additional loggers as needed.
 *
 * TODO: The constructor accepts Monolog-specific level types. To align with PSR-3:
 * 1. Accept PSR-3 log level strings (Psr\Log\LogLevel constants) instead of Monolog\Level
 * 2. Convert to Monolog levels internally using Logger::toMonologLevel()
 *
 * @package OpenEMR\Common\Logging
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class SystemLogger implements LoggerInterface
{
    use LoggerTrait;

    private LoggerInterface $logger;

    const LOG_LEVEL_DEBUG = "DEBUG";

    private readonly ErrorLogHandler $handler;

    /**
     * True when no level was passed, so the threshold follows the
     * system_error_logging global, which may load after construction.
     */
    private readonly bool $levelFromGlobals;

    /**
     * @param value-of<Level::VALUES>|value-of<Level::NAMES>|Level|LogLevel::*|null $logLevel null follows the system_error_logging global
     */
    public function __construct(int|string|Level|null $logLevel = null)
    {
        /**
         * We use mono
         */
        $this->logger = new Logger('OpenEMR');

        // Override switch (this allows hard-coded setting of log level since there are several
        //  cases that are outside of the globals context if the developer needs to turn on
        //  DEBUG for them)
        // $logLevel = Level::Debug;

        $this->levelFromGlobals = $logLevel === null;

//        $facility = LOG_SYSLOG; // @see syslog constants https://www.php.net/manual/en/network.constants.php
//        // Change the logger level to see what logs you want to log
//        $this->logger->pushHandler(new Monolog\Handler\ErrorLogHandler('OpenEMR - ', $facility, $logLevel));
        $this->handler = new ErrorLogHandler(ErrorLogHandler::OPERATING_SYSTEM, $logLevel ?? self::globalLevel());
        $formatter = new LineFormatter("%channel%.%level_name%: %message% %context% %extra%");
        $formatter->includeStacktraces(true);
        $this->handler->setFormatter($formatter);
        $this->logger->pushHandler($this->handler);
        $this->logger->pushProcessor(new PsrLogMessageProcessor(removeUsedContextFields: true));
    }

    /**
     * The threshold the system_error_logging global selects right now.
     */
    private static function globalLevel(): Level
    {
        return OEGlobalsBag::getInstance()->get('system_error_logging') === self::LOG_LEVEL_DEBUG
            ? Level::Debug
            : Level::Warning;
    }

    /**
     * The shared logger is built before interface/globals.php loads the
     * database globals, so re-read the configured level on each call.
     */
    private function refreshLevel(): void
    {
        if ($this->levelFromGlobals) {
            $this->handler->setLevel(self::globalLevel());
        }
    }

    /**
     * Logs with an arbitrary level.
     *
     * @param mixed $level
     * @param string|Stringable $message
     */
    public function log($level, $message, array $context = []): void
    {
        $this->refreshLevel();
        $context = $this->escapeVariables($context);
        $this->logger->log($level, $message, $context);
    }

    /**
     * @param array<int|string, mixed> $dictionary
     */
    private function escapeVariables(array $dictionary, int $recurseLimit = 0)
    {
        if ($recurseLimit > 25) {
            return "Cannot escape further. Maximum nested limit reached";
        }

        // the inner library may already be safely escaping values, but we don't want to assume that
        // so we go through and make sure we use the OpenEMR errorLogEscape to make sure nothing
        // hits the log file that could be an attack vector
        // if we have a different LogHandler this logic may need to be revisited.
        $escapedDict = [];
        foreach ($dictionary as $key => $value) {
            $escapedKey = $this->escapeValue($key);
            if (is_array($value)) {
                $escapedDict[$key] = $this->escapeVariables($value, $recurseLimit + 1);
            } elseif ($key === 'exception' && $value instanceof \Throwable) {
                // Pass through for Monolog's stack trace formatting
                $escapedDict[$key] = $value;
            } elseif (is_object($value)) {
                try {
                    $object = json_encode($value);
                    $escapedDict[$escapedKey] = $this->escapeValue($object);
                } catch (\Throwable $error) {
                    error_log($error->getMessage());
                }
            } else {
                $escapedDict[$escapedKey] = $this->escapeValue($value);
            }
        }
        return $escapedDict;
    }

    /**
     * Safely escape a single value that can be written out to a log file.
     */
    private function escapeValue($var): string
    {
        return errorLogEscape($var);
    }
}
