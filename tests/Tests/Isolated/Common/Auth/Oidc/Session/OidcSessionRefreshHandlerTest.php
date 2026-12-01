<?php

/**
 * Isolated tests for the OIDC session-refresh handler.
 *
 * Every dependency is mocked — no database, HTTP, or session writes.
 * Covers all branches in {@see OidcSessionRefreshHandler::handle()}.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Session;

use OpenEMR\Common\Auth\Oidc\Audit\OidcRefreshAuditLoggerInterface;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryClient;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryException;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcProviderMetadata;
use OpenEMR\Common\Auth\Oidc\Event\OidcRefreshValidationEvent;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcAccountPolicyInterface;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionRefreshHandler;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidationException;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class OidcSessionRefreshHandlerTest extends TestCase
{
    private const ISSUER = 'https://securetoken.google.com/my-project';
    private const AUDIENCE = 'my-client-id';
    private const JWKS_URI = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';
    private const SUBJECT = 'firebase-uid-abc';
    private const USERNAME = 'dr_smith';
    private const USER_ID = 7;
    private const ID_TOKEN = 'header.payload.signature';

    private OidcTokenValidator&MockObject $tokenValidator;
    private OidcDiscoveryClient&MockObject $discoveryClient;
    private OidcRefreshAuditLoggerInterface&MockObject $auditLogger;
    private OidcAccountPolicyInterface&MockObject $accountPolicy;
    private EventDispatcher $eventDispatcher;

    private OidcSessionRefreshHandler $handler;

    protected function setUp(): void
    {
        $this->tokenValidator = $this->createMock(OidcTokenValidator::class);
        $this->discoveryClient = $this->createMock(OidcDiscoveryClient::class);
        $this->auditLogger = $this->createMock(OidcRefreshAuditLoggerInterface::class);
        $this->accountPolicy = $this->createMock(OidcAccountPolicyInterface::class);
        $this->eventDispatcher = new EventDispatcher();

        $this->handler = new OidcSessionRefreshHandler(
            $this->tokenValidator,
            $this->discoveryClient,
            $this->auditLogger,
            $this->accountPolicy,
            eventDispatcher: $this->eventDispatcher,
        );
    }

    // ---------------------------------------------------------------
    // Discovery failure
    // ---------------------------------------------------------------

    public function testDiscoveryFailureReturns401(): void
    {
        $this->discoveryClient->method('getMetadata')->willThrowException(new OidcDiscoveryException('down'));

        $this->auditLogger->expects(self::once())->method('discoveryFailed')->with(self::USERNAME);

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('token_invalid', $result->body['error']);
    }

    // ---------------------------------------------------------------
    // Token validation failure
    // ---------------------------------------------------------------

    public function testTokenValidationFailureReturns401(): void
    {
        $this->stubDiscovery();
        $this->tokenValidator->method('validate')->willThrowException(new OidcTokenValidationException('bad'));

        $this->auditLogger->expects(self::once())->method('tokenValidationFailed')->with(self::USERNAME);

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('token_invalid', $result->body['error']);
    }

    // ---------------------------------------------------------------
    // Issuer mismatch
    // ---------------------------------------------------------------

    public function testIssuerMismatchReturns401(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation('https://evil-issuer.example.com');

        $this->auditLogger->expects(self::once())->method('issuerMismatch')->with(self::USERNAME);

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('issuer_mismatch', $result->body['error']);
    }

    // ---------------------------------------------------------------
    // Subject mismatch
    // ---------------------------------------------------------------

    public function testSubjectMismatchReturns401(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation(self::ISSUER, 'different-subject');

        $this->auditLogger->expects(self::once())->method('subjectMismatch')->with(self::USERNAME);

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('subject_mismatch', $result->body['error']);
    }

    public function testEmptySessionSubjectIsRejected(): void
    {
        // An OIDC session that somehow lost its sub binding must not be
        // refreshable — otherwise any token from the same issuer/audience
        // could keep it alive (token substitution).
        $this->auditLogger->expects(self::once())->method('subjectMismatch')->with(self::USERNAME);
        // Discovery and token validation must NOT be touched.
        $this->discoveryClient->expects(self::never())->method('getMetadata');
        $this->tokenValidator->expects(self::never())->method('validate');

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, '', self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('subject_missing', $result->body['error']);
    }

    // ---------------------------------------------------------------
    // Success
    // ---------------------------------------------------------------

    public function testSuccessfulRefreshReturns200WithExpiresAt(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();

        $this->auditLogger->expects(self::once())->method('refreshSucceeded')->with(self::USERNAME);

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertTrue($result->success);
        self::assertSame(200, $result->httpStatus);
        self::assertTrue($result->body['success']);
        self::assertArrayHasKey('expires_at', $result->body);
        self::assertIsInt($result->body['expires_at']);
        self::assertNotNull($result->validatedToken);
    }

    // ---------------------------------------------------------------
    // Account checks
    // ---------------------------------------------------------------

    public function testAccountPolicyIsAskedAboutTheSessionsUserAndIdentity(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();

        $this->accountPolicy->expects(self::once())
            ->method('denyReason')
            ->with(self::callback(static fn (ExternalIdentityMapping $identity): bool =>
                $identity->userId === self::USER_ID
                && $identity->issuer === self::ISSUER
                && $identity->externalId === self::SUBJECT))
            ->willReturn(null);

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertTrue($result->success);
    }

    public function testDisabledAccountEndsTheSession(): void
    {
        // A fresh, valid token for the right person is not enough: an account
        // disabled since sign-in must not stay signed in.
        $this->stubDiscovery();
        $this->stubTokenValidation();
        $this->accountPolicy->method('denyReason')->willReturn('user is not active');

        $this->auditLogger->expects(self::once())->method('refreshRejected')->with(self::USERNAME, 'user is not active');
        $this->auditLogger->expects(self::never())->method('refreshSucceeded');

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('refresh_rejected', $result->body['error']);
    }

    public function testSessionWithoutUserIdIsRejectedWithoutAskingThePolicy(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();
        $this->accountPolicy->expects(self::never())->method('denyReason');

        $this->auditLogger->expects(self::once())->method('refreshRejected')->with(self::USERNAME, 'no user ID in session');

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, 0);

        self::assertFalse($result->success);
        self::assertSame('refresh_rejected', $result->body['error']);
    }

    // ---------------------------------------------------------------
    // Provider re-validation event
    // ---------------------------------------------------------------

    public function testProviderListenerCanRejectTheRefresh(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();
        $this->eventDispatcher->addListener(
            OidcRefreshValidationEvent::EVENT_NAME,
            static function (OidcRefreshValidationEvent $event): void {
                $event->reject('token tenant not in allowlist');
            },
        );

        $this->auditLogger->expects(self::once())->method('refreshRejected')->with(self::USERNAME, 'token tenant not in allowlist');

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
        self::assertSame(401, $result->httpStatus);
        self::assertSame('refresh_rejected', $result->body['error']);
    }

    public function testProviderRejectionWithoutReasonIsStillAudited(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();
        $this->eventDispatcher->addListener(
            OidcRefreshValidationEvent::EVENT_NAME,
            static function (OidcRefreshValidationEvent $event): void {
                $event->reject('');
            },
        );

        $this->auditLogger->expects(self::once())->method('refreshRejected')->with(self::USERNAME, 'denied by provider policy');

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($result->success);
    }

    public function testProviderListenerSeesTheFreshTokenAfterTheAccountChecks(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();
        $seen = null;
        $this->eventDispatcher->addListener(
            OidcRefreshValidationEvent::EVENT_NAME,
            static function (OidcRefreshValidationEvent $event) use (&$seen): void {
                $seen = $event;
            },
        );

        $result = $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertTrue($result->success);
        self::assertInstanceOf(OidcRefreshValidationEvent::class, $seen);
        self::assertSame(self::SUBJECT, $seen->token->identity->externalId);
        self::assertSame(self::USERNAME, $seen->username);
    }

    public function testProviderListenerIsNotAskedWhenTheAccountChecksFail(): void
    {
        $this->stubDiscovery();
        $this->stubTokenValidation();
        $this->accountPolicy->method('denyReason')->willReturn('external identity is no longer linked');
        $dispatched = false;
        $this->eventDispatcher->addListener(
            OidcRefreshValidationEvent::EVENT_NAME,
            static function () use (&$dispatched): void {
                $dispatched = true;
            },
        );

        $this->handler->handle(self::ID_TOKEN, self::ISSUER, self::AUDIENCE, self::SUBJECT, self::USERNAME, self::USER_ID);

        self::assertFalse($dispatched);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function stubDiscovery(): void
    {
        $metadata = new OidcProviderMetadata(
            issuer: self::ISSUER,
            jwksUri: self::JWKS_URI,
        );
        $this->discoveryClient->method('getMetadata')->willReturn($metadata);
    }

    private function stubTokenValidation(string $issuer = self::ISSUER, string $subject = self::SUBJECT): void
    {
        $identity = new NormalizedIdentity(
            externalId: $subject,
            issuer: $issuer,
        );
        $token = new ValidatedToken(
            identity: $identity,
            claims: ['sub' => $subject, 'iss' => $issuer],
            expiresAt: new \DateTimeImmutable('+1 hour'),
            jti: 'refresh-jti-1',
            revocationKey: 'refresh-jti-1',
        );
        $this->tokenValidator->method('validate')->willReturn($token);
    }
}
