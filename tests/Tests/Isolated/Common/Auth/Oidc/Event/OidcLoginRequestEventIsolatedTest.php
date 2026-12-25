<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Event;

use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OidcLoginRequestEventIsolatedTest extends TestCase
{
    #[Test]
    public function startsUnhandled(): void
    {
        $event = new OidcLoginRequestEvent('id.token', Request::create('/'));

        self::assertNull($event->getIdentity());
        self::assertNull($event->getToken());
        self::assertNull($event->getAudience());
        self::assertFalse($event->isPropagationStopped());
    }

    #[Test]
    public function keepsTheReportedSignInAndStopsPropagation(): void
    {
        $event = new OidcLoginRequestEvent('id.token', Request::create('/'));
        $identity = new ExternalIdentityMapping(7, 'https://idp.example', 'subject');
        $token = self::token('https://idp.example', 'subject');

        $event->authenticate($identity, $token, 'client');

        self::assertSame($identity, $event->getIdentity());
        self::assertSame($token, $event->getToken());
        self::assertSame('client', $event->getAudience());
        self::assertTrue($event->isPropagationStopped());
    }

    #[Test]
    public function refusesALinkForAnotherSubject(): void
    {
        $event = new OidcLoginRequestEvent('id.token', Request::create('/'));

        $this->expectException(\DomainException::class);
        $event->authenticate(
            new ExternalIdentityMapping(7, 'https://idp.example', 'someone-else'),
            self::token('https://idp.example', 'subject'),
            'client',
        );
    }

    #[Test]
    public function refusesALinkForAnotherIssuer(): void
    {
        $event = new OidcLoginRequestEvent('id.token', Request::create('/'));

        $this->expectException(\DomainException::class);
        $event->authenticate(
            new ExternalIdentityMapping(7, 'https://other.example', 'subject'),
            self::token('https://idp.example', 'subject'),
            'client',
        );
    }

    private static function token(string $issuer, string $subject): ValidatedToken
    {
        return new ValidatedToken(new NormalizedIdentity($subject, $issuer), [], new \DateTimeImmutable('@2000'), null, 'key');
    }
}
