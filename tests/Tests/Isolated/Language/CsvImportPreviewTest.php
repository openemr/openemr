<?php

/**
 * Tests the page that previews an uploaded translation CSV.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cyril Beslay <cicoub13@users.noreply.github.com>
 * @copyright Copyright (c) 2027 Cyril Beslay
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Language;

use Composer\Pcre\Preg;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Tests\Isolated\Common\Database\FakeAuditedConnection;
use OpenEMR\Tests\Isolated\Common\Database\FakeRecordSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CsvImportPreviewTest extends TestCase
{
    private string $csvPath;

    protected function setUp(): void
    {
        $this->csvPath = sys_get_temp_dir() . '/openemr-language-csv-' . uniqid('', true);

        // Lets sql.inc.php define its functions without opening a connection.
        require_once __DIR__ . '/../../../../rector-bootstrap.php';
        require_once __DIR__ . '/../../../../library/sql.inc.php';
        require_once __DIR__ . '/fixtures/activate-lang-tab.php';

        $connection = new FakeAuditedConnection();
        $connection->result = new FakeRecordSet([['lang_id' => '2', 'lang_description' => 'Swedish']]);
        $GLOBALS['adodb'] = ['db' => $connection];
        $GLOBALS['disable_translation'] = true;

        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', 'admin');
        $session->set('csrf_private_key', 'test-key');
        SessionWrapperFactory::getInstance()->setActiveSession($session);
        (new \ReflectionProperty(AclMain::class, 'superuserCache'))->setValue(null, ['admin' => true]);

        CurrentRequest::set(new HttpRestRequest(request: ['language_id' => '2']));
        $_FILES['language_file'] = ['tmp_name' => $this->csvPath];
    }

    protected function tearDown(): void
    {
        unlink($this->csvPath);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function longDefinitionProvider(): array
    {
        return [
            'ASCII' => [str_repeat('a', 1200)],
            // Two bytes each, so byte 1,000 of the line falls inside a letter.
            'accented' => [str_repeat('é', 1200)],
        ];
    }

    #[DataProvider('longDefinitionProvider')]
    public function testKeepsAnUnquotedLineOverOneThousandBytesInOneRow(string $definition): void
    {
        file_put_contents($this->csvPath, "constant_name,definition\nLong,$definition\nShort,kort\n");

        $this->assertSame(
            [['constant_name', 'definition'], ['Long', $definition], ['Short', 'kort']],
            $this->previewedRows(),
        );
    }

    /**
     * Renders the page and returns the rows it hands to the importer script.
     */
    private function previewedRows(): mixed
    {
        $langModuleFlag = true;
        ob_start();
        try {
            require __DIR__ . '/../../../../interface/language/csv/validate_csv.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        $matches = [];
        $this->assertSame(1, Preg::match('/data-rows="([^"]*)"/', $html, $matches));
        return json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }
}
