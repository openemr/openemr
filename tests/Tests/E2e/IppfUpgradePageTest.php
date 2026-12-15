<?php

/**
 * E2e test: the IPPF upgrade page needs an administrator's login and a form
 * token. The test never posts a valid form, so the conversion never runs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\PantherTestCase;

class IppfUpgradePageTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    private const PAGE = '/ippf_upgrade.php?site=default';
    private const CONVERT_BUTTON = 'Convert Database';

    #[Test]
    public function testWithoutALoginThePageSendsYouToTheLoginPage(): void
    {
        try {
            $this->base();
            $this->client->request('GET', self::PAGE);
            $this->assertSame('OpenEMR Login', $this->client->getTitle(), 'The page should redirect to the login page');
            $this->assertStringNotContainsString(self::CONVERT_BUTTON, $this->client->getPageSource());
        } finally {
            $this->client->quit();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAnAdministratorSeesTheFormWithAToken(): void
    {
        try {
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $this->client->request('GET', self::PAGE);
            $this->client->waitFor('button[name="form_submit"]', 30);

            $token = $this->client->findElement(WebDriverBy::cssSelector('input[name="csrf_token_form"]'))->getAttribute('value');
            $this->assertNotEmpty($token, 'The form should carry a token');
        } finally {
            $this->client->quit();
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testAPostWithoutTheTokenIsRefused(): void
    {
        try {
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $status = $this->client->executeAsyncScript(
                <<<'JS'
                const done = arguments[arguments.length - 1];
                fetch(webroot_url + arguments[0], {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: new URLSearchParams({form_submit: arguments[1]}),
                }).then(function (response) { done(response.status); }, function (error) { done(String(error)); });
                JS,
                [self::PAGE, self::CONVERT_BUTTON]
            );
            $this->assertSame(403, $status, 'A post without the token should be refused');
        } finally {
            $this->client->quit();
        }
    }
}
