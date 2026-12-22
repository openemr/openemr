<?php

/**
 * Turns an exception that escaped an API controller into a JSON error response.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\Subscriber;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Core\OEHttpKernel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

class ExceptionHandlerListener implements EventSubscriberInterface
{
    public const UNEXPECTED_ERROR_MESSAGE = 'An unexpected server error occurred.';

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => 'onExceptionEvent',
        ];
    }

    public function onExceptionEvent(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $kernel = $event->getKernel();
        if ($kernel instanceof OEHttpKernel) {
            $kernel->getSystemLogger()->error('ExceptionHandlerListener unhandled exception', ['exception' => $exception]);
        }
        $event->setResponse(self::createResponse($exception));
    }

    /**
     * HTTP and OAuth exceptions with a 4xx status describe the client's mistake, so their
     * messages pass through. Any other message, including a 5xx HTTP or OAuth exception
     * that wraps a lower-level one, can carry SQL fragments, file paths, or other internal
     * detail, so the client gets a generic one and the log keeps the original.
     */
    private static function createResponse(\Throwable $exception): JsonResponse
    {
        $status = match (true) {
            $exception instanceof HttpException => $exception->getStatusCode(),
            $exception instanceof OAuthServerException => $exception->getHttpStatusCode(),
            default => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return new JsonResponse([
                'error' => 'An error occurred',
                'message' => self::UNEXPECTED_ERROR_MESSAGE,
                'code' => 0,
            ], $status);
        }
        return new JsonResponse([
            'error' => 'An error occurred',
            'message' => $exception->getMessage(),
            'code' => $exception->getCode(),
        ], $status);
    }
}
