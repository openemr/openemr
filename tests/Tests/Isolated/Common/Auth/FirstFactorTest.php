<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class FirstFactorTest extends TestCase
{
    private const GOOGLE_ON = ['google_signin_enabled' => true, 'google_signin_client_id' => 'client'];
    private const GOOGLE_POST = ['used_google_signin' => 'true', 'google_signin_token' => 'token'];
    private const PASSWORD_POST = ['authUser' => 'admin', 'clearPass' => 'pass'];
    private const OIDC_POST = [OidcLoginRequestEvent::ID_TOKEN_FIELD => 'id.token.value'];

    #[TestWith([FirstFactor::Password, false])]
    #[TestWith([FirstFactor::GoogleSignIn, true])]
    #[TestWith([FirstFactor::Oidc, true])]
    public function testOnlyAnIdentityProviderSignInIsExternal(FirstFactor $firstFactor, bool $expected): void
    {
        $this->assertSame($expected, $firstFactor->isExternal());
    }

    /**
     * @param array<string, mixed> $globals
     * @param array<string, string|list<string>> $post
     */
    #[DataProvider('loginPostProvider')]
    public function testOfLoginPost(array $globals, array $post, ?FirstFactor $expected): void
    {
        $this->assertSame($expected, FirstFactor::ofLoginPost(Request::create('/', 'POST', $post)->request, new OEGlobalsBag($globals)));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, string|list<string>>, ?FirstFactor}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function loginPostProvider(): array
    {
        return [
            'password' => [[], self::PASSWORD_POST, FirstFactor::Password],
            'empty password still names one' => [[], ['authUser' => '', 'clearPass' => ''], FirstFactor::Password],
            'no password' => [[], ['authUser' => 'admin'], null],
            'password is an array' => [[], ['authUser' => 'admin', 'clearPass' => ['x']], null],
            'nothing' => [self::GOOGLE_ON, [], null],
            'google sign-in' => [self::GOOGLE_ON, self::GOOGLE_POST, FirstFactor::GoogleSignIn],
            'google wins over a password' => [self::GOOGLE_ON, self::GOOGLE_POST + self::PASSWORD_POST, FirstFactor::GoogleSignIn],
            'google sign-in disabled' => [[], self::GOOGLE_POST, null],
            'google disabled falls back to the password' => [[], self::GOOGLE_POST + self::PASSWORD_POST, FirstFactor::Password],
            'no client id' => [['google_signin_enabled' => true], self::GOOGLE_POST, null],
            'google not used' => [self::GOOGLE_ON, ['used_google_signin' => '', 'google_signin_token' => 'token'], null],
            'google used flag is zero' => [self::GOOGLE_ON, ['used_google_signin' => '0', 'google_signin_token' => 'token'], null],
            'no token' => [self::GOOGLE_ON, ['used_google_signin' => 'true', 'google_signin_token' => ''], null],
            'token is an array' => [self::GOOGLE_ON, ['used_google_signin' => 'true', 'google_signin_token' => ['x']], null],
            'oidc sign-in' => [[], self::OIDC_POST, FirstFactor::Oidc],
            'oidc wins over google and a password' => [self::GOOGLE_ON, self::OIDC_POST + self::GOOGLE_POST + self::PASSWORD_POST, FirstFactor::Oidc],
            'empty oidc token falls back to the password' => [[], [OidcLoginRequestEvent::ID_TOKEN_FIELD => ''] + self::PASSWORD_POST, FirstFactor::Password],
            'oidc token is an array' => [[], [OidcLoginRequestEvent::ID_TOKEN_FIELD => ['x']], null],
        ];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     */
    #[DataProvider('loginRequestProvider')]
    public function testOfLoginRequest(array $query, array $post, ?FirstFactor $expected): void
    {
        $request = Request::create('/interface/main/main_screen.php?' . http_build_query($query), 'POST', $post);

        $this->assertSame($expected, FirstFactor::ofLoginRequest($request, new OEGlobalsBag([])));
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>, ?FirstFactor}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function loginRequestProvider(): array
    {
        $marker = ['new_login_session_management' => '1'];
        return [
            'password login' => [['auth' => 'login'], $marker + self::PASSWORD_POST, FirstFactor::Password],
            'oidc login' => [['auth' => 'login'], $marker + self::OIDC_POST, FirstFactor::Oidc],
            'not a login' => [[], $marker + self::PASSWORD_POST, null],
            'logout' => [['auth' => 'logout'], $marker + self::PASSWORD_POST, null],
            'no login marker' => [['auth' => 'login'], self::OIDC_POST, null],
            'no first factor' => [['auth' => 'login'], $marker, null],
        ];
    }
}
