<?php

/**
 * Tests for SecurityHeadersSubscriber
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http\SecurityHeaders;

use OpenEMR\Common\Http\SecurityHeaders\SecurityHeaderPolicy;
use OpenEMR\Common\Http\SecurityHeaders\SecurityHeadersSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeadersSubscriberTest extends TestCase
{
    public function testAddsHeadersToTheMainResponse(): void
    {
        $response = $this->handle(new Response('ok'), HttpKernelInterface::MAIN_REQUEST);

        self::assertSame(['nosniff'], $response->headers->all('X-Content-Type-Options'));
        self::assertSame(['SAMEORIGIN'], $response->headers->all('X-Frame-Options'));
    }

    public function testKeepsAHeaderTheControllerSet(): void
    {
        $response = $this->handle(
            new Response('ok', Response::HTTP_OK, ['X-Frame-Options' => 'DENY']),
            HttpKernelInterface::MAIN_REQUEST,
        );

        self::assertSame(['DENY'], $response->headers->all('X-Frame-Options'));
    }

    public function testKeepsAHeaderAnotherListenerSet(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event): void {
            $event->getResponse()->headers->set('Referrer-Policy', 'no-referrer');
        });

        $response = $this->handle(new Response('ok'), HttpKernelInterface::MAIN_REQUEST, $dispatcher);

        self::assertSame(['no-referrer'], $response->headers->all('Referrer-Policy'));
    }

    public function testUsesSettingsLoadedWhileHandlingTheRequest(): void
    {
        $environment = new ParameterBag();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, static function () use ($environment): void {
            $environment->set('OPENEMR__HEADER_REFERRER_POLICY', 'no-referrer');
        });

        $response = $this->handle(new Response('ok'), HttpKernelInterface::MAIN_REQUEST, $dispatcher, $environment);

        self::assertSame(['no-referrer'], $response->headers->all('Referrer-Policy'));
    }

    public function testLeavesSubRequestsAlone(): void
    {
        $response = $this->handle(new Response('ok'), HttpKernelInterface::SUB_REQUEST);

        self::assertFalse($response->headers->has('X-Content-Type-Options'));
    }

    private function handle(
        Response $response,
        int $requestType,
        EventDispatcher $dispatcher = new EventDispatcher(),
        ParameterBag $environment = new ParameterBag(),
    ): Response {
        $dispatcher->addSubscriber(new SecurityHeadersSubscriber(
            static fn(): SecurityHeaderPolicy => SecurityHeaderPolicy::fromEnvironment($environment),
        ));
        $request = new Request(attributes: ['_controller' => static fn(): Response => $response]);

        return (new HttpKernel($dispatcher, new ControllerResolver()))->handle($request, $requestType);
    }
}
