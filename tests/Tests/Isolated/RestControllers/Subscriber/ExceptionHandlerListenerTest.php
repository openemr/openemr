<?php

/**
 * Tests for ExceptionHandlerListener.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\Subscriber;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEHttpKernel;
use OpenEMR\RestControllers\Subscriber\ExceptionHandlerListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ExceptionHandlerListenerTest extends TestCase
{
    private const INTERNAL_DETAIL = 'SQLSTATE[42S02]: Base table or view not found in /var/www/openemr/src/Secret.php';

    public function testUnexpectedExceptionGetsGenericMessageAndIsLogged(): void
    {
        $exception = new \RuntimeException(self::INTERNAL_DETAIL, 42);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('ExceptionHandlerListener unhandled exception', ['exception' => $exception]);
        $kernel = $this->createMock(OEHttpKernel::class);
        $kernel->method('getSystemLogger')->willReturn($logger);

        $response = $this->dispatch($kernel, $exception);

        $this->assertGenericServerError($response, Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    #[DataProvider('serverSideFailureProvider')]
    public function testServerSideFailureGetsGenericMessage(\Throwable $exception, int $expectedStatus): void
    {
        $response = $this->dispatch($this->createMock(HttpKernelInterface::class), $exception);

        $this->assertGenericServerError($response, $expectedStatus);
    }

    /**
     * @return array<string, array{\Throwable, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function serverSideFailureProvider(): array
    {
        return [
            'PHP error' => [new \TypeError(self::INTERNAL_DETAIL), Response::HTTP_INTERNAL_SERVER_ERROR],
            'HTTP 500 wrapping a lower-level message' => [
                new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, self::INTERNAL_DETAIL),
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ],
            'HTTP 503' => [
                new HttpException(Response::HTTP_SERVICE_UNAVAILABLE, self::INTERNAL_DETAIL),
                Response::HTTP_SERVICE_UNAVAILABLE,
            ],
            'OAuth server_error' => [
                OAuthServerException::serverError(self::INTERNAL_DETAIL),
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ],
        ];
    }

    public function testHttpExceptionKeepsItsStatusAndMessage(): void
    {
        $response = $this->dispatch(
            $this->createMock(HttpKernelInterface::class),
            new NotFoundHttpException('Route not found'),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame(
            ['error' => 'An error occurred', 'message' => 'Route not found', 'code' => 0],
            Json::decode($this->content($response)),
        );
    }

    public function testOAuthServerExceptionKeepsItsStatusAndMessage(): void
    {
        $exception = OAuthServerException::invalidRequest('client_id');

        $response = $this->dispatch($this->createMock(HttpKernelInterface::class), $exception);

        $this->assertSame($exception->getHttpStatusCode(), $response->getStatusCode());
        $this->assertSame(
            ['error' => 'An error occurred', 'message' => $exception->getMessage(), 'code' => $exception->getCode()],
            Json::decode($this->content($response)),
        );
    }

    private function dispatch(HttpKernelInterface $kernel, \Throwable $exception): Response
    {
        $event = new ExceptionEvent(
            $kernel,
            HttpRestRequest::create('/apis/default/api/patient'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
        (new ExceptionHandlerListener())->onExceptionEvent($event);
        $response = $event->getResponse();
        $this->assertInstanceOf(Response::class, $response);
        return $response;
    }

    private function content(Response $response): string
    {
        $content = $response->getContent();
        $this->assertIsString($content);
        return $content;
    }

    private function assertGenericServerError(Response $response, int $expectedStatus): void
    {
        $this->assertSame($expectedStatus, $response->getStatusCode());
        $body = $this->content($response);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertSame(
            ['error' => 'An error occurred', 'message' => ExceptionHandlerListener::UNEXPECTED_ERROR_MESSAGE, 'code' => 0],
            Json::decode($body),
        );
    }
}
