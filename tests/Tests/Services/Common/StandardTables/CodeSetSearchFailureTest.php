<?php

/**
 * Checks that the code lookups throw for a code type or table they can't search.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\StandardTables;

use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class CodeSetSearchFailureTest extends TestCase
{
    private const MISSING_TABLE_ID = 9901;
    private const MISSING_JOIN_TABLE_ID = 9902;

    /** @var array<string, array<string, mixed>> */
    private array $originalCodeTypes;

    /** @var array<int, array<string, mixed>> */
    private array $originalTables;

    protected function setUp(): void
    {
        $this->originalCodeTypes = CodeTypeRegistry::codeTypes();
        $this->originalTables = CodeTypeRegistry::codeExternalTables();

        $icd10 = $this->originalTables[1];
        $this->setRegistry('codeTypes', $this->originalCodeTypes + [
            'TEST_NO_TABLE' => ['id' => 9901, 'external' => self::MISSING_TABLE_ID],
            'TEST_NO_JOIN' => ['id' => 9902, 'external' => self::MISSING_JOIN_TABLE_ID],
        ]);
        $this->setRegistry('codeExternalTables', $this->originalTables + [
            self::MISSING_TABLE_ID => [EXT_TABLE_NAME => 'test_missing_codes'] + $icd10,
            self::MISSING_JOIN_TABLE_ID => [
                EXT_JOINS => [[JOIN_TABLE => 'test_missing_join', JOIN_FIELDS => ['1=1']]],
            ] + $icd10,
        ]);
    }

    protected function tearDown(): void
    {
        $this->setRegistry('codeTypes', $this->originalCodeTypes);
        $this->setRegistry('codeExternalTables', $this->originalTables);
    }

    public function testUndefinedCodeTypeThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Code type not active or not defined: NOT_A_CODE_TYPE');

        code_set_search('NOT_A_CODE_TYPE', 'term');
    }

    public function testMissingTableThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Missing table in code set search: 'test_missing_codes'");

        code_set_search('TEST_NO_TABLE', 'term');
    }

    public function testMissingJoinTableThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Missing join table in code set search: 'test_missing_join'");

        code_set_search('TEST_NO_JOIN', 'term');
    }

    public function testMissingJoinTableThrowsFromTheDescriptionLookup(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Missing join table in code set search: 'test_missing_join'");

        lookup_code_descriptions('TEST_NO_JOIN:1');
    }

    /**
     * @param array<array<string, mixed>> $value
     */
    private function setRegistry(string $property, array $value): void
    {
        (new ReflectionProperty(CodeTypeRegistry::class, $property))->setValue(null, $value);
    }
}
