<?php

/**
 * Removing a second factor and registering a U2F key both take the current password.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;

use function Symfony\Component\String\u;

final class SecondFactorPasswordTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const REGISTRATIONS = '/interface/usergroup/mfa_registrations.php';
    private const TOTP = '/interface/usergroup/mfa_totp.php';
    private const U2F = '/interface/usergroup/mfa_u2f.php';
    private const TOTP_NAME = 'App Based 2FA';

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    /**
     * @return array{Client, string}
     */
    private function signInAsNewUser(): array
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        return $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
    }

    /**
     * @param array<string, string> $password the password field, or nothing to leave it out
     */
    private function removeTotp(Client $http, string $token, array $password): void
    {
        $http->post($this->baseUrl . self::REGISTRATIONS, ['form_params' => $password + [
            'csrf_token_form' => $token,
            'form_delete_method' => 'TOTP',
            'form_delete_name' => self::TOTP_NAME,
        ]]);
    }

    private function hasTotp(Client $http): bool
    {
        return str_contains((string)$http->get($this->baseUrl . self::REGISTRATIONS)->getBody(), self::TOTP_NAME);
    }

    #[Test]
    public function removingAFactorTakesThePassword(): void
    {
        [$http, $token] = $this->signInAsNewUser();
        $shown = $http->post($this->baseUrl . self::TOTP, ['form_params' => [
            'csrf_token_form' => $token, 'action' => 'reg2', 'clearPass' => self::CLINICIAN_PASSWORD,
        ]]);
        $secret = u((string)$shown->getBody())->match('/<p>\s*([A-Z2-7]{16,64})\s*<\/p>/')[1] ?? null;
        $this->assertIsString($secret, 'the page shows the new key');
        $code = (new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg')))->getCode($secret);
        $http->post($this->baseUrl . self::TOTP, ['form_params' => [
            'csrf_token_form' => $token, 'action' => 'reg3', 'totp_code' => $code,
        ]]);
        $this->assertTrue($this->hasTotp($http), 'the factor is registered');

        $this->removeTotp($http, $token, []);
        $this->assertTrue($this->hasTotp($http), 'the factor stays without a password');

        $this->removeTotp($http, $token, ['clearPass' => 'wrong']);
        $this->assertTrue($this->hasTotp($http), 'the factor stays after a wrong password');

        $this->removeTotp($http, $token, ['clearPass' => self::CLINICIAN_PASSWORD]);
        $this->assertFalse($this->hasTotp($http), 'the factor is removed with the password');
    }

    /**
     * Posts a U2F registration that is not valid, so nothing is ever registered.
     */
    private function registerU2f(Client $http, string $token, string $password): ResponseInterface
    {
        return $http->post($this->baseUrl . self::U2F, ['allow_redirects' => false, 'form_params' => [
            'csrf_token_form' => $token,
            'action' => 'reg2',
            'clearPass' => $password,
            'form_name' => 'Fixture key',
            'form_request' => '{"version":"U2F_V2","challenge":"fixture","appId":"fixture"}',
            'form_registration' => '{"registrationData":"fixture","clientData":"fixture"}',
        ]]);
    }

    #[Test]
    public function registeringAU2fKeyTakesThePassword(): void
    {
        [$http, $token] = $this->signInAsNewUser();

        foreach (['', 'wrong'] as $password) {
            $refused = $this->registerU2f($http, $token, $password);
            $this->assertSame(302, $refused->getStatusCode());
            $this->assertStringContainsString('action=reg1&error=auth', $refused->getHeaderLine('Location'));
        }

        $accepted = $this->registerU2f($http, $token, self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $accepted->getStatusCode(), 'the password is accepted');
        $this->assertStringContainsString('Registration error', (string)$accepted->getBody(), 'the invalid key is what fails');
    }
}
