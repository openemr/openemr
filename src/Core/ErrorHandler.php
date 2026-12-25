<?php

/**
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core;

use ErrorException;
use Psr\Http\Message\{
    ResponseFactoryInterface,
    ResponseInterface,
    StreamFactoryInterface,
};
use Psr\Log\{LoggerInterface, LogLevel};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

use function defined;
use function error_reporting;
use function header;
use function http_response_code;
use function is_int;
use function is_string;
use function set_error_handler;
use function set_exception_handler;
use function sprintf;
use function strcasecmp;

use const E_COMPILE_ERROR;
use const E_COMPILE_WARNING;
use const E_CORE_ERROR;
use const E_CORE_WARNING;
use const E_DEPRECATED;
use const E_ERROR;
use const E_NOTICE;
use const E_PARSE;
use const E_RECOVERABLE_ERROR;
use const E_USER_DEPRECATED;
use const E_USER_ERROR;
use const E_USER_NOTICE;
use const E_USER_WARNING;
use const E_WARNING;

readonly class ErrorHandler
{
    // Error bodies are plain text. Without this PHP sends text/html, and the
    // exception string shown when error display is on would render as HTML.
    private const BODY_CONTENT_TYPE = 'text/plain; charset=utf-8';

    private bool $isCli;

    public function __construct(
        private LoggerInterface $logger,
        private ResponseFactoryInterface $rf,
        private StreamFactoryInterface $sf,
        private ErrorHandlingMode $errorMode,
        private bool $shouldDisplayErrors,
    ) {
        $this->isCli = (PHP_SAPI === 'cli');
    }

    /**
     * Logs PHP errors or promotes them to ErrorExceptions, depending on the
     * mode, respecting the current error_reporting level (including @)
     *
     * @link https://www.php.net/manual/en/function.set-error-handler.php
     */
    public function handleError(
        int $errno,
        string $errstr,
        string $errfile,
        int $errline,
    ): bool {
        // If the current error_reporting error level matches the specified
        // severity, handle the error in the configured manner. With this check,
        // `@` error suppression (or changes to `error_reporting`) are respected.
        if ((error_reporting() & $errno) !== 0) {
            match ($this->errorMode) {
                ErrorHandlingMode::Log => $this->logger->log(
                    self::pickErrorLevel($errno),
                    'PHP error: {message} ({file}:{line})',
                    [
                        'errno' => $errno,
                        'message' => $errstr,
                        'file' => $errfile,
                        'line' => $errline,
                    ],
                ),
                ErrorHandlingMode::Throw => throw new ErrorException($errstr, 0, $errno, $errfile, $errline),
            };
            // True means "handled", which makes PHP carry on. PHP stops the
            // script for these two, so return false to let it.
            return $errno !== E_USER_ERROR && $errno !== E_RECOVERABLE_ERROR;
        }
        // Legacy pages run in Log mode, where vendor libraries raise `@`
        // suppressed deprecations on purpose. Leave whatever error_reporting
        // masks out of the log.
        if ($this->errorMode === ErrorHandlingMode::Log) {
            return false;
        }
        // If the current error_reporting DOES NOT capture the error level,
        // still log deprecation warnings even if they're turned off at runtime.
        // Under PHPUnit, throw anyway so tests do not silently swallow them.
        if ($errno === E_USER_DEPRECATED || $errno === E_DEPRECATED) {
            if (defined('PHPUNIT_COMPOSER_INSTALL')) {
                throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
            }
            $this->logger->warning('Deprecated: {message} ({file}:{line})', [
                'message' => $errstr,
                'file' => $errfile,
                'line' => $errline,
            ]);
        }
        // "If the function returns false then the normal error handler
        // continues."
        return false;
    }

    /**
     * Handler for uncaught exceptions. This will do a few things:
     * - Log information about the exception and stack trace
     * - Set HTTP status codes for web requests
     * - Render some basic information that an error occurred
     * - Abort the request
     */
    public function handleException(Throwable $e): never
    {
        $this->logUncaughtException($e);

        // CLI scripts simply exit nonzero
        if ($this->isCli) {
            exit(1);
        }

        $response = $this->buildResponse($e);

        if (!headers_sent()) {
            http_response_code($response->getStatusCode());
            foreach ($this->headerLines($response) as $header) {
                header($header['line'], $header['replace']);
            }
        }

        echo (string)$response->getBody();
        exit();
    }

    /**
     * The header() calls for a response. The first value of each header
     * replaces one the page already set, such as a text/html Content-Type, so
     * the client does not get two. Set-Cookie always adds, so cookies set
     * earlier (e.g. the session) are kept. Separate from handleException() so
     * it can be tested without exiting the process.
     *
     * @return list<array{line: string, replace: bool}>
     */
    public function headerLines(ResponseInterface $response): array
    {
        $lines = [];
        foreach ($response->getHeaders() as $name => $values) {
            $replace = strcasecmp($name, 'Set-Cookie') !== 0;
            foreach ($values as $value) {
                $lines[] = ['line' => sprintf('%s: %s', $name, $value), 'replace' => $replace];
                $replace = false;
            }
        }
        return $lines;
    }

    /**
     * Builds the HTTP response for an uncaught exception. Separate from
     * handleException() so it can be tested without exiting the process.
     */
    public function buildResponse(Throwable $e): ResponseInterface
    {
        // Future scope: create a body based on request context (e.g. accept
        // headers, etc).
        if ($e instanceof HttpExceptionInterface) {
            $response = $this->rf->createResponse($e->getStatusCode());
            foreach ($e->getHeaders() as $header => $value) {
                $response = $response->withAddedHeader($header, $this->normalizeHeaderValue($header, $value));
            }
            // Send the status text so clients get a readable error. The
            // exception message can hold internal details, so it is only
            // shown when error display is on, like the 500 path below.
            $message = $response->getReasonPhrase();
            if ($message === '') {
                $message = 'An error has occurred.';
            }
            if ($this->shouldDisplayErrors) {
                $message .= "\n$e";
            }
            // A Content-Length copied from the exception would not match the new body.
            return $response
                ->withoutHeader('Content-Length')
                ->withHeader('Content-Type', self::BODY_CONTENT_TYPE)
                ->withBody($this->sf->createStream($message));
        }

        // Default: nondescript 500 error.
        $message = 'An error has occurred.';
        if ($this->shouldDisplayErrors) {
            $message .= "\n$e";
        }

        return $this->rf->createResponse(500)
            ->withHeader('Content-Type', self::BODY_CONTENT_TYPE)
            ->withBody($this->sf->createStream($message));
    }

    /**
     * @return string|list<string>
     */
    private function normalizeHeaderValue(string $header, mixed $value): string|array
    {
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $entry) {
                if (!is_string($entry) && !is_int($entry)) {
                    throw new \UnexpectedValueException(sprintf(
                        'HttpExceptionInterface header "%s" array entry must be string or int; got %s',
                        $header,
                        get_debug_type($entry),
                    ));
                }
                $normalized[] = (string)$entry;
            }
            return $normalized;
        }
        if (is_string($value) || is_int($value)) {
            return (string)$value;
        }
        throw new \UnexpectedValueException(sprintf(
            'HttpExceptionInterface header "%s" must be string, int, or array; got %s',
            $header,
            get_debug_type($value),
        ));
    }

    private function logUncaughtException(Throwable $e): void
    {
        if ($e instanceof HttpExceptionInterface) {
            $code = $e->getStatusCode();
            $logLevel = match (true) {
                $code < 300 => LogLevel::DEBUG,
                $code < 400 => LogLevel::INFO,
                $code < 500 => LogLevel::NOTICE,
                default => LogLevel::WARNING,
            };
            $this->logger->log($logLevel, 'Caught {type} with code {code}', [
                'type' => $e::class,
                'code' => $code,
            ]);
            return;
        }

        // Fallback: log everything else at a high severity. This will very
        // likely get toned down over time.
        $this->logger->critical('Uncaught exception!', [
            'exception' => $e,
        ]);
    }

    /**
     * Configures the runtime with this class's `handleError` as the system
     * error handler.
     */
    public function installErrorHandler(int $level = E_ALL): void
    {
        set_error_handler($this->handleError(...), $level);
    }

    /**
     * Configures the runtime with this class's `handleException` as the system
     * fallback exception handler. Only exceptions that are uncaught will reach
     * it; locally-handled exceptions are not changed.
     */
    public function installExceptionHandler(): void
    {
        set_exception_handler($this->handleException(...));
    }

    /**
     * Based on Monolog\ErrorHandler::defaultErrorLevelMap(), except that notices
     * and deprecations are warnings: SystemLogger drops anything lower by
     * default, and error_reporting already filtered them. The literal
     * 2048 is E_STRICT, which is removed in PHP 8.4 but retained here so
     * lookups still resolve if a legacy caller passes the raw int.
     *
     * @return LogLevel::*
     */
    private static function pickErrorLevel(int $phpErrorLevel): string
    {
        return match ($phpErrorLevel) {
            E_ERROR, E_CORE_ERROR => LogLevel::CRITICAL,
            E_PARSE, E_COMPILE_ERROR => LogLevel::ALERT,
            E_USER_ERROR, E_RECOVERABLE_ERROR => LogLevel::ERROR,
            E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_USER_WARNING,
            E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED, 2048 => LogLevel::WARNING,
            default => LogLevel::CRITICAL,
        };
    }
}
