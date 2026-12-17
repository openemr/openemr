<?php

/**
 * E2e test: the Folders view of the Documents page.
 *
 * With "Documents Folders View" on, the Documents page offers a Folders view next to the classic folder tree. The
 * view lists a patient's documents, and the user's pick (classic or Folders) is saved as a user setting, so it
 * follows the user to another computer. With the setting off the page is the stock page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\PantherTestCase;

class DocumentsFolderViewTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    /**
     * Marks the fixture rows (patient pubpid, document name), so cleanup
     * removes only what this test created.
     */
    private const FIXTURE_MARKER = 'e2e-test-documents-folder-view';
    private const GLOBAL_NAME = 'documents_folder_view';
    private const VIEW_SETTING = 'documents_folder_view_pick';

    private ?string $savedGlobal = null;
    private bool $changedGlobal = false;
    private ?string $savedPick = null;
    private bool $pickCaptured = false;
    private int $pid = 0;
    private int $documentId = 0;

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testFoldersViewListsTheDocumentsAndRemembersThePick(): void
    {
        try {
            $this->insertFixtureData('tree');
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $this->client->request('GET', $this->dashboardUrl($this->pid));
            $this->openDocumentsPage();

            // "Available, opens in the classic folder tree": the classic tree is shown, Folders is one click away.
            $this->client->waitFor('#docViewFolders');
            $this->assertFalse($this->isHidden('documentsClassic'), 'The page should open in the classic tree');

            $this->client->getWebDriver()->findElement(WebDriverBy::id('docViewFolders'))->click();
            $crawler = $this->client->waitFor('#docRows tr');
            $this->assertStringContainsString(
                self::FIXTURE_MARKER,
                $crawler->filter('#docRows')->text(),
                'The Folders view should list the patient\'s document'
            );

            // The pick is a user setting, not browser storage: it is in the database when the next page opens.
            $this->client->wait(30)->until(
                fn(): bool => $this->savedPick() === 'folders',
                'The pick of the Folders view was not saved as a user setting'
            );
            $this->openDocumentsPage();
            $this->client->waitFor('#docViewFolders');
            $this->assertTrue($this->isHidden('documentsClassic'), 'The page should open in the view the user picked');

            $this->client->getWebDriver()->findElement(WebDriverBy::id('docViewClassic'))->click();
            $this->client->wait(30)->until(
                fn(): bool => $this->savedPick() === 'classic',
                'The pick of the classic tree was not saved as a user setting'
            );
        } finally {
            try {
                if (isset($this->client)) {
                    $this->client->quit();
                }
            } finally {
                $this->cleanUpFixtureData();
            }
        }
    }

    #[Test]
    #[Depends('testLoginAuthorized')]
    public function testTheDocumentsPageIsTheStockPageWithTheSettingOff(): void
    {
        try {
            $this->insertFixtureData('off');
            $this->base();
            $this->login(LoginTestData::username, LoginTestData::password);
            $this->client->request('GET', $this->dashboardUrl($this->pid));
            $this->openDocumentsPage();

            $crawler = $this->client->waitFor('#documents_list');
            $this->assertCount(0, $crawler->filter('#docViewFolders'), 'With the setting off there is no Folders button');
            $this->assertCount(0, $crawler->filter('#documentsViewBar'), 'With the setting off the page has no view bar');
        } finally {
            try {
                if (isset($this->client)) {
                    $this->client->quit();
                }
            } finally {
                $this->cleanUpFixtureData();
            }
        }
    }

    private function openDocumentsPage(): void
    {
        $this->client->request('GET', '/controller.php?document&list&patient_id=' . $this->pid);
    }

    private function isHidden(string $id): bool
    {
        return $this->client->executeScript('var e = document.getElementById(arguments[0]); return !e || e.hidden === true;', [$id]) === true;
    }

    private function savedPick(): ?string
    {
        $value = QueryUtils::fetchSingleValue(
            'SELECT setting_value FROM user_settings WHERE setting_user = 1 AND setting_label = ?',
            'setting_value',
            [self::VIEW_SETTING]
        );
        return is_string($value) ? $value : null;
    }

    private function insertFixtureData(string $folderViewSetting): void
    {
        $this->cleanUpFixtureData();

        // The personal setting is read before anything changes, so teardown restores exactly what it saw.
        $this->savedPick = $this->savedPick();
        $this->pickCaptured = true;

        $value = QueryUtils::fetchSingleValue('SELECT gl_value FROM globals WHERE gl_name = ? AND gl_index = 0', 'gl_value', [self::GLOBAL_NAME]);
        $this->savedGlobal = is_string($value) ? $value : null;
        QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', [self::GLOBAL_NAME, $folderViewSetting]);
        $this->changedGlobal = true;

        QueryUtils::sqlStatementThrowException('DELETE FROM user_settings WHERE setting_user = 1 AND setting_label = ?', [self::VIEW_SETTING]);

        $this->pid = $this->toInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS pid FROM patient_data', 'pid'));
        QueryUtils::sqlInsert(
            'INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, date) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$this->pid, self::FIXTURE_MARKER, 'Folder', 'Viewtest', '1970-01-01', 'Female']
        );

        // A document row is enough for the list: the Folders view lists rows, it does not open the files.
        $this->documentId = $this->toInt(QueryUtils::generateId());
        QueryUtils::sqlInsert(
            'INSERT INTO documents (id, type, size, date, url, mimetype, foreign_id, docdate, name, owner, revision) VALUES (?, ?, 1, NOW(), ?, ?, ?, CURDATE(), ?, 1, NOW())',
            [$this->documentId, 'file_url', 'file:///tmp/' . self::FIXTURE_MARKER . '.txt', 'text/plain', $this->pid, self::FIXTURE_MARKER . '.txt']
        );
        $categoryId = $this->toInt(QueryUtils::fetchSingleValue('SELECT `id` FROM `categories` WHERE `parent` <> 0 ORDER BY `id` LIMIT 1', 'id'));
        QueryUtils::sqlInsert('INSERT INTO categories_to_documents (category_id, document_id) VALUES (?, ?)', [$categoryId, $this->documentId]);
    }

    private function cleanUpFixtureData(): void
    {
        if ($this->changedGlobal) {
            if ($this->savedGlobal === null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM globals WHERE gl_name = ? AND gl_index = 0', [self::GLOBAL_NAME]);
            } else {
                QueryUtils::sqlStatementThrowException('REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', [self::GLOBAL_NAME, $this->savedGlobal]);
            }
            $this->changedGlobal = false;
            $this->savedGlobal = null;
        }

        if ($this->pickCaptured) {
            QueryUtils::sqlStatementThrowException('DELETE FROM user_settings WHERE setting_user = 1 AND setting_label = ?', [self::VIEW_SETTING]);
            if ($this->savedPick !== null) {
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO user_settings (setting_user, setting_label, setting_value) VALUES (1, ?, ?)',
                    [self::VIEW_SETTING, $this->savedPick]
                );
            }
            $this->savedPick = null;
            $this->pickCaptured = false;
        }

        QueryUtils::sqlStatementThrowException(
            'DELETE FROM categories_to_documents WHERE document_id IN (SELECT id FROM documents WHERE name = ?)',
            [self::FIXTURE_MARKER . '.txt']
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE name = ?', [self::FIXTURE_MARKER . '.txt']);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pubpid = ?', [self::FIXTURE_MARKER]);
    }

    private function toInt(mixed $value): int
    {
        if (!is_numeric($value)) {
            $this->fail('Expected a number from the database, got ' . get_debug_type($value));
        }
        return (int) $value;
    }
}
