<?php

/**
 * Isolated tests for ClientScopeEditPolicy: which scopes an administrator may give an existing client.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\ClientScopeEditPolicy;
use OpenEMR\Common\Auth\OpenIDConnect\ClientScopeRejectedException;
use OpenEMR\Common\Auth\OpenIDConnect\ClientScopeRejection;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ScopeRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientScopeEditPolicyIsolatedTest extends TestCase
{
    private const SERVER_SCOPES = [
        'openid',
        'api:oemr',
        'patient/Patient.read',
        'user/Patient.read',
        'user/messagetemplaterender.read',
        'system/Patient.read',
    ];

    public function testAddingAnOfferedScopeKeepsTheRestAndRevokesNothing(): void
    {
        $client = self::client(['openid', 'api:oemr', 'user/Patient.read'], confidential: true);

        $change = $this->policy()->change($client, ['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'], ['openid', 'api:oemr', 'user/Patient.read']);

        self::assertSame(['openid', 'api:oemr', 'user/Patient.read'], $change->previous);
        self::assertSame(['openid', 'api:oemr', 'user/Patient.read', 'user/messagetemplaterender.read'], $change->scopes);
        self::assertSame(['user/messagetemplaterender.read'], $change->added);
        self::assertSame([], $change->removed);
        self::assertTrue($change->hasChanges());
        self::assertFalse($change->requiresTokenRevocation());
    }

    public function testRemovingAScopeRequiresTokenRevocation(): void
    {
        $client = self::client(['openid', 'user/Patient.read', 'system/Patient.read'], confidential: true, jwksUri: 'https://app.example/jwks');

        $change = $this->policy()->change($client, ['openid', 'user/Patient.read'], ['openid', 'user/Patient.read', 'system/Patient.read']);

        self::assertSame(['system/Patient.read'], $change->removed);
        self::assertSame([], $change->added);
        self::assertTrue($change->requiresTokenRevocation());
    }

    public function testResubmittingTheSameScopesIsNoChange(): void
    {
        $client = self::client(['openid', 'user/Patient.read'], confidential: true);

        $change = $this->policy()->change($client, ['user/Patient.read', 'openid', 'openid'], ['openid', 'user/Patient.read']);

        self::assertFalse($change->hasChanges());
        self::assertSame(['user/Patient.read', 'openid'], $change->scopes);
    }

    public function testAScopeTheServerNoLongerOffersMayStay(): void
    {
        $client = self::client(['openid', 'user/retired.read'], confidential: true);

        $change = $this->policy()->change($client, ['openid', 'user/retired.read', 'user/Patient.read'], ['openid', 'user/retired.read']);

        self::assertSame(['user/Patient.read'], $change->added);
    }

    /**
     * @return array<string, array{list<string>, bool, ?string, list<string>, ClientScopeRejection, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectionProvider(): array
    {
        return [
            'no scopes left' => [['openid'], true, null, [], ClientScopeRejection::NoScopes, ''],
            'scope the server does not offer' => [['openid'], true, null, ['openid', 'user/notareal.read'], ClientScopeRejection::UnknownScope, 'user/notareal.read'],
            'malformed scope' => [['openid'], true, null, ['openid', 'system:Patient.read'], ClientScopeRejection::UnknownScope, 'system:Patient.read'],
            'user scope on a public client' => [['openid', 'patient/Patient.read'], false, null, ['openid', 'patient/Patient.read', 'user/Patient.read'], ClientScopeRejection::ConfidentialClientOnly, 'user/Patient.read'],
            'system scope on a public client' => [['openid'], false, 'https://app.example/jwks', ['openid', 'system/Patient.read'], ClientScopeRejection::ConfidentialClientOnly, 'system/Patient.read'],
            'system scope without a key set' => [['openid'], true, null, ['openid', 'system/Patient.read'], ClientScopeRejection::SystemScopeNeedsJwks, 'system/Patient.read'],
        ];
    }

    /**
     * @param list<string> $current
     * @param list<string> $requested
     */
    #[DataProvider('rejectionProvider')]
    public function testAnEditBreakingARegistrationRuleIsRefused(
        array $current,
        bool $confidential,
        ?string $jwksUri,
        array $requested,
        ClientScopeRejection $rejection,
        string $scope,
    ): void {
        $client = self::client($current, $confidential, $jwksUri);

        try {
            $this->policy()->change($client, $requested, $current);
            self::fail('The edit should have been refused');
        } catch (ClientScopeRejectedException $ex) {
            self::assertSame($rejection, $ex->rejection);
            self::assertSame($scope, $ex->scope);
        }
        self::assertSame($current, $client->getScopes(), 'A refused edit leaves the client as it was');
    }

    public function testAnEditFromAPageShowingOtherScopesIsRefused(): void
    {
        // Another administrator removed user/Patient.read after this page loaded with it.
        $client = self::client(['openid'], confidential: true);

        try {
            $this->policy()->change($client, ['openid', 'user/Patient.read', 'api:oemr'], ['openid', 'user/Patient.read']);
            self::fail('The edit should have been refused');
        } catch (ClientScopeRejectedException $ex) {
            self::assertSame(ClientScopeRejection::ChangedSinceLoaded, $ex->rejection);
        }
    }

    public function testAScopeWithWhitespaceIsRefusedEvenWhenItParses(): void
    {
        // Saved and reloaded, this would split into a patient/ scope and an unchecked system/ scope.
        $scope = 'patient/Patient.rs?x=1 system/Patient.read';
        $repository = $this->createStub(ScopeRepository::class);
        $repository->method('getScopeEntityByIdentifier')->willReturn(ScopeEntity::createFromString($scope));
        $client = self::client(['openid'], confidential: false);

        try {
            (new ClientScopeEditPolicy($repository))->change($client, ['openid', $scope], ['openid']);
            self::fail('The edit should have been refused');
        } catch (ClientScopeRejectedException $ex) {
            self::assertSame(ClientScopeRejection::UnknownScope, $ex->rejection);
            self::assertSame($scope, $ex->scope);
        }
    }

    public function testASystemScopeIsAllowedWithAnInlineKeySet(): void
    {
        $client = self::client(['openid'], confidential: true, jwks: '{"keys":[{"kty":"RSA"}]}');

        $change = $this->policy()->change($client, ['openid', 'system/Patient.read'], ['openid']);

        self::assertSame(['system/Patient.read'], $change->added);
    }

    public function testTheConfidentialFlagIsReadAsTheDatabaseReturnsIt(): void
    {
        $client = self::client(['openid'], confidential: true);
        $client->setIsConfidential('1');

        $change = $this->policy()->change($client, ['openid', 'user/Patient.read'], ['openid']);

        self::assertSame(['user/Patient.read'], $change->added);
    }

    public function testAddableScopesOfferOnlyWhatThisClientCouldBeGiven(): void
    {
        $public = self::client(['openid'], confidential: false);
        $confidential = self::client(['openid', 'user/Patient.read'], confidential: true);

        self::assertSame(['api:oemr', 'patient/Patient.read'], $this->policy()->addableScopes($public, self::SERVER_SCOPES));
        self::assertSame(
            ['api:oemr', 'patient/Patient.read', 'user/messagetemplaterender.read'],
            $this->policy()->addableScopes($confidential, self::SERVER_SCOPES)
        );
    }

    private function policy(): ClientScopeEditPolicy
    {
        $repository = $this->createStub(ScopeRepository::class);
        $repository->method('getScopeEntityByIdentifier')->willReturnCallback(
            static fn (string $scope): ?ScopeEntity => in_array($scope, self::SERVER_SCOPES, true) ? ScopeEntity::createFromString($scope) : null
        );
        return new ClientScopeEditPolicy($repository);
    }

    /**
     * @param list<string> $scopes
     */
    private static function client(array $scopes, bool $confidential, ?string $jwksUri = null, ?string $jwks = null): ClientEntity
    {
        $client = new ClientEntity();
        $client->setIdentifier('test-client');
        $client->setName('Test client');
        $client->setScopes($scopes);
        $client->setIsConfidential($confidential);
        if ($jwksUri !== null) {
            $client->setJwksUri($jwksUri);
        }
        if ($jwks !== null) {
            $client->setJwks($jwks);
        }
        return $client;
    }
}
