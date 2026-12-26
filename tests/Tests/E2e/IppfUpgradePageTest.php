<?php

/**
 * E2e test: the IPPF upgrade page needs an administrator's login and a form
 * token, and Convert Database turns a GCAC issue into a visit form. The test
 * database is already UTF-8, so the run skips the character set conversion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\JavaScriptExecutor;
use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Common\Database\QueryUtils;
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
    private const GCAC_TITLE = 'e2e-ippf-upgrade';
    // A high encounter number keeps the fixture clear of other tests' rows.
    private const GCAC_ENCOUNTER = 888777001;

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

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testConvertDatabaseTurnsAnIssueIntoAVisitForm(): void
    {
        // Stop before pressing Convert Database if it would rewrite every table.
        $charset = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT DEFAULT_CHARACTER_SET_NAME AS charset_name
            FROM information_schema.SCHEMATA
            WHERE SCHEMA_NAME = DATABASE()
            SQL,
            'charset_name',
        );
        $this->assertIsString($charset);
        $this->assertStringStartsWith('utf8', $charset, 'The test database should already be UTF-8');
        $gcacTables = QueryUtils::fetchRecordsNoLog(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['lists_ippf_gcac'],
        );
        if ($gcacTables !== []) {
            // @codeCoverageIgnoreStart
            // Defensive: no install creates this table, so only a hand-built IPPF database reaches here.
            $this->markTestSkipped('The database already has a lists_ippf_gcac table, which this test would drop');
            // @codeCoverageIgnoreEnd
        }
        $this->removeGcacRows();
        $this->insertGcacFixture();
        try {
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $this->client->request('GET', self::PAGE);
            $this->client->waitFor('button[name="form_submit"]', 30);
            $this->client->findElement(WebDriverBy::cssSelector('button[name="form_submit"]'))->click();
            // Read the text in one call: the page can reload between finding an element and reading it.
            $this->client->wait(60)->until(
                static fn(JavaScriptExecutor $driver): bool => $driver->executeScript(
                    'return document.body !== null && document.body.textContent.includes(arguments[0]);',
                    ['Done. Inserted 1 visit forms.']
                ) === true,
                'Convert Database did not report the visit form it inserted'
            );

            $this->assertStringNotContainsString('Query Error', $this->client->getPageSource());
            $forms = QueryUtils::fetchRecordsNoLog(
                'SELECT id FROM forms WHERE formdir = ? AND encounter = ?',
                ['LBFgcac', self::GCAC_ENCOUNTER],
            );
            $this->assertCount(1, $forms, 'The issue should become one visit form');
        } finally {
            $this->client->quit();
            $this->removeGcacRows();
            QueryUtils::sqlStatementThrowException('DROP TABLE lists_ippf_gcac');
        }
    }

    private function insertGcacFixture(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            CREATE TABLE lists_ippf_gcac (
                id BIGINT(20) NOT NULL,
                client_status VARCHAR(255) NOT NULL DEFAULT '',
                in_ab_proc VARCHAR(255) NOT NULL DEFAULT '',
                ab_location VARCHAR(255) NOT NULL DEFAULT '',
                rec_compl VARCHAR(255) NOT NULL DEFAULT '',
                contrameth VARCHAR(255) NOT NULL DEFAULT '',
                fol_compl VARCHAR(255) NOT NULL DEFAULT '',
                PRIMARY KEY (id)
            )
            SQL,
        );
        $issue = QueryUtils::sqlInsert(
            'INSERT INTO lists (pid, type, title, begdate) VALUES (1, ?, ?, NOW())',
            ['ippf_gcac', self::GCAC_TITLE],
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO lists_ippf_gcac VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$issue, 'maaa', 'proc', 'ma', 'none', 'none', 'none'],
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO issue_encounter (pid, list_id, encounter, resolved) VALUES (1, ?, ?, 0)',
            [$issue, self::GCAC_ENCOUNTER],
        );
    }

    private function removeGcacRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE lbf_data FROM lbf_data
            JOIN forms ON forms.form_id = lbf_data.form_id
            WHERE forms.formdir = ? AND forms.encounter = ?
            SQL,
            ['LBFgcac', self::GCAC_ENCOUNTER],
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM forms WHERE formdir = ? AND encounter = ?',
            ['LBFgcac', self::GCAC_ENCOUNTER],
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM issue_encounter WHERE encounter = ?', [self::GCAC_ENCOUNTER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE type = ? AND title = ?', ['ippf_gcac', self::GCAC_TITLE]);
    }
}
