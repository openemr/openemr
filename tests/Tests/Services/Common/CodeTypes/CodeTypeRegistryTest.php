<?php

/**
 * Tests that CodeTypeRegistry reads the code types from the database and copies them to the legacy globals.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\CodeTypes;

use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Codes\ExternalCodesCreatedEvent;
use PHPUnit\Framework\TestCase;

final class CodeTypeRegistryTest extends TestCase
{
    private string $configuredSearchType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuredSearchType = OEGlobalsBag::getInstance()->getString('default_search_code_type');
        CodeTypeRegistry::reset();
    }

    protected function tearDown(): void
    {
        CodeTypeRegistry::reset();
        OEGlobalsBag::getInstance()->set('default_search_code_type', $this->configuredSearchType);
        parent::tearDown();
    }

    public function testCodeTypesListsTheActiveTypesInSequence(): void
    {
        $keys = QueryUtils::fetchTableColumn(
            'SELECT `ct_key` FROM `code_types` WHERE `ct_active` = 1 ORDER BY `ct_seq`, `ct_key`',
            'ct_key'
        );

        $codeTypes = CodeTypeRegistry::codeTypes();

        $this->assertNotSame([], $codeTypes);
        $this->assertSame($keys, array_keys($codeTypes));
        $this->assertSame($codeTypes, OEGlobalsBag::getInstance()->get('code_types'));
    }

    public function testCodeExternalTablesFillsItsGlobal(): void
    {
        $tables = CodeTypeRegistry::codeExternalTables();

        $this->assertSame('codes', $tables[0][EXT_TABLE_NAME]);
        $this->assertTrue($tables[10][SKIP_TOTAL_TABLE_COUNT]);
        $this->assertSame($tables, OEGlobalsBag::getInstance()->get('code_external_tables'));
    }

    public function testCodeExternalTablesIncludesATableAddedToTheGlobal(): void
    {
        $global = CodeTypeRegistry::codeExternalTables();
        define_external_table($global, 9999, 'module_codes', 'code', 'long_name', 'short_name');
        OEGlobalsBag::getInstance()->set('code_external_tables', $global);

        $tables = CodeTypeRegistry::codeExternalTables();
        $this->assertSame('module_codes', $tables[9999][EXT_TABLE_NAME] ?? null);
        $this->assertSame('codes', $tables[0][EXT_TABLE_NAME] ?? null);
    }

    public function testCodeExternalTablesKeepsATableAddedBeforeTheFirstCall(): void
    {
        $global = [];
        define_external_table($global, 9999, 'site_codes', 'code', 'long_name', 'short_name');
        OEGlobalsBag::getInstance()->set('code_external_tables', $global);

        $tables = CodeTypeRegistry::codeExternalTables();

        $this->assertSame('site_codes', $tables[9999][EXT_TABLE_NAME] ?? null);
        $this->assertSame('codes', $tables[0][EXT_TABLE_NAME] ?? null);
        $this->assertSame($tables, OEGlobalsBag::getInstance()->get('code_external_tables'));
    }

    public function testCtExternalOptionsIncludesWhatAListenerAdds(): void
    {
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $listener = static function (ExternalCodesCreatedEvent $event): void {
            $options = $event->getExternalCodeData();
            self::assertIsArray($options);
            $event->setExternalCodeData($options + ['9999' => 'Module code set']);
        };
        $dispatcher->addListener(ExternalCodesCreatedEvent::EVENT_HANDLE, $listener);
        try {
            $options = CodeTypeRegistry::ctExternalOptions();
        } finally {
            $dispatcher->removeListener(ExternalCodesCreatedEvent::EVENT_HANDLE, $listener);
        }

        $this->assertSame('Module code set', $options['9999'] ?? null);
        $this->assertSame($options, OEGlobalsBag::getInstance()->get('ct_external_options'));
    }

    public function testCtExternalOptionsIncludesOptionsAddedToTheGlobal(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $bag->set('ct_external_options', ['9998' => 'Added before the first call']);

        $global = CodeTypeRegistry::ctExternalOptions();
        $this->assertSame('Added before the first call', $global['9998'] ?? null);

        $bag->set('ct_external_options', $global + ['9999' => 'Added after the first call']);

        $options = CodeTypeRegistry::ctExternalOptions();
        $this->assertSame('Added before the first call', $options['9998'] ?? null);
        $this->assertSame('Added after the first call', $options['9999'] ?? null);
        $this->assertArrayHasKey('0', $options);
    }

    public function testKeepsAConfiguredSearchTypeThatIsNotTheFirstActiveType(): void
    {
        $last = array_key_last(CodeTypeRegistry::codeTypes());
        $this->assertNotSame(array_key_first(CodeTypeRegistry::codeTypes()), $last);
        CodeTypeRegistry::reset();
        OEGlobalsBag::getInstance()->set('default_search_code_type', $last);

        CodeTypeRegistry::codeTypes();

        $this->assertSame($last, OEGlobalsBag::getInstance()->getString('default_search_code_type'));
    }

    public function testReplacesASearchTypeThatIsNotActiveWithTheFirstActiveType(): void
    {
        OEGlobalsBag::getInstance()->set('default_search_code_type', 'NO-SUCH-TYPE');

        $codeTypes = CodeTypeRegistry::codeTypes();

        $this->assertSame(
            array_key_first($codeTypes),
            OEGlobalsBag::getInstance()->getString('default_search_code_type')
        );
    }

    public function testResetClearsTheGlobals(): void
    {
        CodeTypeRegistry::codeTypes();
        CodeTypeRegistry::codeExternalTables();
        CodeTypeRegistry::ctExternalOptions();

        CodeTypeRegistry::reset();

        $bag = OEGlobalsBag::getInstance();
        $this->assertFalse($bag->has('code_types'));
        $this->assertFalse($bag->has('code_external_tables'));
        $this->assertFalse($bag->has('ct_external_options'));
    }
}
