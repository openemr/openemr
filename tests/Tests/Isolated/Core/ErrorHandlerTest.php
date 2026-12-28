<?php

/**
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core;

use ErrorException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\ErrorHandler;
use OpenEMR\Core\ErrorHandlingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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

#[Group('isolated')]
#[Group('core')]
final class ErrorHandlerTest extends TestCase
{
    private function createHandler(
        bool $shouldDisplayErrors = false,
        ErrorHandlingMode $errorMode = ErrorHandlingMode::Throw,
        ?LoggerInterface $logger = null,
    ): ErrorHandler {
        return new ErrorHandler(
            logger: $logger ?? new NullLogger(),
            rf: $this->createStub(ResponseFactoryInterface::class),
            sf: $this->createStub(StreamFactoryInterface::class),
            errorMode: $errorMode,
            shouldDisplayErrors: $shouldDisplayErrors,
        );
    }

    public function testHandleErrorThrowsWhenErrorReportingMatches(): void
    {
        $handler = $this->createHandler();

        // Ensure E_USER_WARNING is in error_reporting
        $originalLevel = error_reporting(E_ALL);
        try {
            $this->expectException(ErrorException::class);
            $this->expectExceptionMessage('Test error');

            $handler->handleError(E_USER_WARNING, 'Test error', '/path/to/file.php', 42);
        } finally {
            error_reporting($originalLevel);
        }
    }

    public function testHandleErrorReturnsFalseWhenSuppressed(): void
    {
        $handler = $this->createHandler();

        // The @ operator sets error_reporting to 0 for the duration of the expression
        $result = @$handler->handleError(E_USER_WARNING, 'Suppressed error', '/path/to/file.php', 42);

        self::assertFalse($result);
    }

    public function testDeprecationThrowsUnderPhpUnitWhenSuppressedInThrowMode(): void
    {
        // PHPUNIT_COMPOSER_INSTALL is defined during test runs, so deprecations
        // always throw in Throw mode regardless of error_reporting level.
        $handler = $this->createHandler();

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated function');

        @$handler->handleError(E_DEPRECATED, 'Deprecated function', '/path/to/file.php', 50);
    }

    public function testSuppressedDeprecationIsNotLoggedInLogMode(): void
    {
        // Vendor libraries raise `@` suppressed deprecations on ordinary legacy
        // pages, so Log mode leaves them out of the log.
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $handler = $this->createHandler(errorMode: ErrorHandlingMode::Log, logger: $logger);

        $result = @$handler->handleError(E_DEPRECATED, 'Deprecated function', '/path/to/file.php', 50);

        self::assertFalse($result, 'Suppressed deprecation should let the normal error handler continue');
        self::assertSame([], $logger->records, 'Log mode should leave out what error_reporting masks');
    }

    public function testErrorHandlerInstallation(): void
    {
        $handler = $this->createHandler();
        $handler->installErrorHandler(E_ALL);
        $old = error_reporting(E_ALL);

        try {
            trigger_error('test error', E_USER_WARNING);
            self::fail('Error handler did not trigger');
        } catch (ErrorException $e) {
            self::assertSame('test error', $e->getMessage());
            self::assertSame(E_USER_WARNING, $e->getSeverity());
        } finally {
            restore_error_handler();
            error_reporting($old);
        }
    }

    public function testHandleErrorLogsInsteadOfThrowsWhenModeIsLog(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $handler = $this->createHandler(errorMode: ErrorHandlingMode::Log, logger: $logger);

        $originalLevel = error_reporting(E_ALL);
        try {
            $result = $handler->handleError(E_USER_WARNING, 'Soft warning', '/path/to/file.php', 42);
        } finally {
            error_reporting($originalLevel);
        }

        self::assertTrue($result, 'Log mode should report the error as handled');
        self::assertCount(1, $logger->records, 'Log mode should emit exactly one record for the handled error');
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level'], 'E_USER_WARNING should map to LogLevel::WARNING');
        self::assertSame('Soft warning', $logger->records[0]['context']['message'], 'Original message goes into context');
        self::assertSame(E_USER_WARNING, $logger->records[0]['context']['errno'], 'errno preserved in context for downstream filters');
        self::assertSame('/path/to/file.php', $logger->records[0]['context']['file'], 'file preserved in context');
        self::assertSame(42, $logger->records[0]['context']['line'], 'line preserved in context');
    }

    #[DataProvider('scriptEndingErrorProvider')]
    public function testLogModeLetsPhpStopTheScriptAfterFatalErrors(int $errno): void
    {
        $handler = $this->createHandler(errorMode: ErrorHandlingMode::Log);

        $originalLevel = error_reporting(E_ALL);
        try {
            $result = $handler->handleError($errno, 'Fatal', '/path/to/file.php', 42);
        } finally {
            error_reporting($originalLevel);
        }

        self::assertFalse($result, 'Returning true would make PHP continue past the error');
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scriptEndingErrorProvider(): array
    {
        return [
            'E_USER_ERROR'        => [E_USER_ERROR],
            'E_RECOVERABLE_ERROR' => [E_RECOVERABLE_ERROR],
        ];
    }

    /**
     * @param LogLevel::* $expectedLevel
     */
    #[DataProvider('errorLevelMapProvider')]
    public function testHandleErrorMapsPhpSeverityToPsrLevel(int $errno, string $expectedLevel): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $handler = $this->createHandler(errorMode: ErrorHandlingMode::Log, logger: $logger);

        $originalLevel = error_reporting(E_ALL);
        try {
            $handler->handleError($errno, 'msg', '/f.php', 1);
        } finally {
            error_reporting($originalLevel);
        }

        self::assertSame($expectedLevel, $logger->records[0]['level'], 'PHP severity should map to a level the default logger keeps');
    }

    /**
     * @return array<string, array{int, LogLevel::*}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function errorLevelMapProvider(): array
    {
        return [
            'E_ERROR'             => [E_ERROR, LogLevel::CRITICAL],
            'E_WARNING'           => [E_WARNING, LogLevel::WARNING],
            'E_PARSE'             => [E_PARSE, LogLevel::ALERT],
            'E_NOTICE'            => [E_NOTICE, LogLevel::WARNING],
            'E_CORE_ERROR'        => [E_CORE_ERROR, LogLevel::CRITICAL],
            'E_CORE_WARNING'      => [E_CORE_WARNING, LogLevel::WARNING],
            'E_COMPILE_ERROR'     => [E_COMPILE_ERROR, LogLevel::ALERT],
            'E_COMPILE_WARNING'   => [E_COMPILE_WARNING, LogLevel::WARNING],
            'E_USER_ERROR'        => [E_USER_ERROR, LogLevel::ERROR],
            'E_USER_WARNING'      => [E_USER_WARNING, LogLevel::WARNING],
            'E_USER_NOTICE'       => [E_USER_NOTICE, LogLevel::WARNING],
            'E_RECOVERABLE_ERROR' => [E_RECOVERABLE_ERROR, LogLevel::ERROR],
            'E_DEPRECATED'        => [E_DEPRECATED, LogLevel::WARNING],
            'E_USER_DEPRECATED'   => [E_USER_DEPRECATED, LogLevel::WARNING],
        ];
    }

    private function createResponseHandler(bool $shouldDisplayErrors = false): ErrorHandler
    {
        // The production factories, so known codes get their standard reason phrase.
        ServiceContainer::reset();
        return new ErrorHandler(
            logger: new NullLogger(),
            rf: ServiceContainer::getResponseFactory(),
            sf: ServiceContainer::getStreamFactory(),
            errorMode: ErrorHandlingMode::Throw,
            shouldDisplayErrors: $shouldDisplayErrors,
        );
    }

    public function testHttpExceptionResponseHasStatusTextBody(): void
    {
        $response = $this->createResponseHandler()
            ->buildResponse(new NotFoundHttpException('Controller not found: Some\Internal\Controller'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Not Found', (string) $response->getBody());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    public function testHttpExceptionResponseReplacesContentType(): void
    {
        $response = $this->createResponseHandler()
            ->buildResponse(new HttpException(404, headers: ['Content-Type' => 'text/html']));

        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    public function testHttpExceptionResponseKeepsHeaders(): void
    {
        $response = $this->createResponseHandler()
            ->buildResponse(new MethodNotAllowedHttpException(['GET', 'POST']));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, POST', $response->getHeaderLine('Allow'));
        self::assertSame('Method Not Allowed', (string) $response->getBody());
    }

    public function testHttpExceptionResponseDropsStaleContentLength(): void
    {
        $response = $this->createResponseHandler()
            ->buildResponse(new HttpException(404, headers: ['Content-Length' => '0']));

        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertSame('Not Found', (string) $response->getBody());
    }

    public function testHttpExceptionWithUnknownStatusGetsGenericBody(): void
    {
        $response = $this->createResponseHandler()
            ->buildResponse(new HttpException(499, 'Client closed request'));

        self::assertSame(499, $response->getStatusCode());
        self::assertSame('An error has occurred.', (string) $response->getBody());
    }

    public function testHttpExceptionResponseIncludesDetailWhenDisplayingErrors(): void
    {
        $response = $this->createResponseHandler(shouldDisplayErrors: true)
            ->buildResponse(new BadRequestHttpException('Missing pid'));

        self::assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringStartsWith("Bad Request\n", $body);
        self::assertStringContainsString('Missing pid', $body);
    }

    public function testOtherExceptionResponseIsGeneric500(): void
    {
        $response = $this->createResponseHandler()
            ->buildResponse(new RuntimeException('SELECT * FROM secrets'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('An error has occurred.', (string) $response->getBody());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    public function testHeaderLinesReplaceHeadersAlreadySent(): void
    {
        $handler = $this->createResponseHandler();
        $response = $handler->buildResponse(new MethodNotAllowedHttpException(['GET', 'POST']));

        $lines = $handler->headerLines($response);

        self::assertContains(['line' => 'Content-Type: text/plain; charset=utf-8', 'replace' => true], $lines);
        self::assertContains(['line' => 'Allow: GET, POST', 'replace' => true], $lines);
    }

    public function testHeaderLinesReplaceOnlyWithTheFirstValue(): void
    {
        $handler = $this->createResponseHandler();
        $response = $handler->buildResponse(new HttpException(404))
            ->withAddedHeader('Link', '</a>; rel=preload')
            ->withAddedHeader('Link', '</b>; rel=preload');

        self::assertSame(
            [
                ['line' => 'Link: </a>; rel=preload', 'replace' => true],
                ['line' => 'Link: </b>; rel=preload', 'replace' => false],
            ],
            array_values(array_filter(
                $handler->headerLines($response),
                static fn(array $header): bool => str_starts_with($header['line'], 'Link: '),
            )),
        );
    }

    public function testHeaderLinesKeepEarlierCookies(): void
    {
        $handler = $this->createResponseHandler();
        $response = $handler->buildResponse(new HttpException(404, headers: ['Set-Cookie' => 'a=1']));

        self::assertContains(['line' => 'Set-Cookie: a=1', 'replace' => false], $handler->headerLines($response));
    }

    // handleException() cannot be unit tested because it calls exit() which
    // terminates the process. Tests run in CLI mode which hits exit(1)
    // immediately after logging.
}
