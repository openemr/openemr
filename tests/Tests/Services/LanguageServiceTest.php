<?php

/**
 * LanguageServiceTest.php
 *
 * Characterizes insert_language_log (interface/language/language.inc.php) and verifies its
 * replacement, LanguageService::insertLanguageLog(), behave identically against the lang_custom
 * table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use Composer\Pcre\PcreException;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\LanguageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LanguageServiceTest extends TestCase
{
    // Every value written by this test (lang_description or constant_name) starts with this
    // prefix, so tearDown() can find and remove exactly the rows this test created.
    private const TAG = 'langsvc-test-';

    /**
     * Loads the legacy delegators under test.
     */
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../interface/language/language.inc.php';
    }

    /**
     * Starts from a table without rows left by an earlier run.
     */
    protected function setUp(): void
    {
        $this->deleteFixtureRows();
    }

    /**
     * Removes the rows this test wrote.
     */
    protected function tearDown(): void
    {
        $this->deleteFixtureRows();
    }

    /**
     * Deletes every lang_custom row whose description or constant carries the test prefix.
     */
    private function deleteFixtureRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `lang_custom` WHERE `lang_description` LIKE ? OR `constant_name` LIKE ?",
            [self::TAG . '%', self::TAG . '%']
        );
    }

    /**
     * @return list<array<mixed>>
     */
    private function fetchRows(string $langDesc, string $consName): array
    {
        return QueryUtils::fetchRecords(
            "SELECT * FROM `lang_custom`"
            . " WHERE `lang_description` COLLATE utf8mb4_bin = ? AND `constant_name` COLLATE utf8mb4_bin = ?",
            [$langDesc, $consName]
        );
    }

    /**
     * Writes a lang_custom row without the service.
     */
    private function insertRow(string $langDesc, string $langCode, ?string $constant): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `lang_custom` SET `lang_description` = ?, `lang_code` = ?, `constant_name` = ?",
            [$langDesc, $langCode, $constant]
        );
    }

    /**
     * Rows matching a lang_description regardless of constant_name (the NEW LANGUAGE branch
     * leaves constant_name NULL, not '').
     *
     * @return list<array<mixed>>
     */
    private function fetchRowsByDescription(string $langDesc): array
    {
        return QueryUtils::fetchRecords(
            "SELECT * FROM `lang_custom` WHERE `lang_description` COLLATE utf8mb4_bin = ?",
            [$langDesc]
        );
    }

    /**
     * @return array<string, array{string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function patternProvider(): array
    {
        return [
            'language code accepted' => ['en', '^[a-z]{2}$', true],
            'uppercase language code rejected' => ['EN', '^[a-z]{2}$', false],
            'three letters rejected' => ['eng', '^[a-z]{2}$', false],
            'slash in pattern is escaped' => ['a/b', 'a/b', true],
            'escaped slash is literal' => ['aXb', 'a/b', false],
            'empty pattern matches anything' => ['anything', '', true],
        ];
    }

    /**
     * check_pattern() through the legacy delegator.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    #[DataProvider('patternProvider')]
    public function testLegacyCheckPattern(string $data, string $pattern, bool $expected): void
    {
        $this->assertSame($expected, $this->legacyCheckPattern($data, $pattern));
    }

    /**
     * Same cases, called on LanguageService directly.
     */
    #[Test]
    #[DataProvider('patternProvider')]
    public function testServiceCheckPattern(string $data, string $pattern, bool $expected): void
    {
        $this->assertSame($expected, LanguageService::checkPattern($data, $pattern));
    }

    /**
     * A pattern that can't run throws, instead of counting as "no match".
     */
    #[Test]
    public function testServiceCheckPatternThrowsWhenThePatternCannotRun(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '1');
        $this->expectException(PcreException::class);
        try {
            LanguageService::checkPattern('aaaaaaaaaa!', '^(a+)+$');
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    /**
     * The .inc.php check_pattern(), with its deprecation notice checked.
     *
     * @deprecated since 8.7.0; delete this method with check_pattern().
     */
    private function legacyCheckPattern(string $data, string $pattern): bool
    {
        $matches = false;
        $this->assertNotice(
            'check_pattern() is deprecated; use ' . LanguageService::class . '::checkPattern().',
            static function () use ($data, $pattern, &$matches): void {
                $matches = check_pattern($data, $pattern);
            }
        );
        return $matches;
    }

    /**
     * The .inc.php insert_language_log(), with its deprecation notice checked.
     *
     * @deprecated since 8.7.0; delete this method with insert_language_log().
     */
    private function legacyInsertLanguageLog(string $langDesc, mixed $langCode, string $consName, mixed $def): void
    {
        $this->assertNotice(
            'insert_language_log() is deprecated; use ' . LanguageService::class . '::insertLanguageLog().',
            static function () use ($langDesc, $langCode, $consName, $def): void {
                insert_language_log($langDesc, $langCode, $consName, $def);
            }
        );
    }

    /**
     * Runs $call with deprecation notices collected instead of thrown, and checks that it raised
     * only $notice.
     */
    private function assertNotice(string $notice, \Closure $call): void
    {
        $notices = [];
        $mode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Warning;
        set_error_handler(static function (int $errno, string $errstr) use (&$notices): bool {
            $notices[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $call();
        } finally {
            restore_error_handler();
            Deprecation::$mode = $mode;
        }
        $this->assertSame(['Deprecated: ' . $notice], $notices);
    }

    /**
     * A number is logged as its text, as the function did before the move.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testDelegatorLogsNumbersAsText(): void
    {
        $desc = self::TAG . 'full-number';
        $cons = self::TAG . 'const-full-number';

        $this->legacyInsertLanguageLog($desc, 42, $cons, 7.5);

        $rows = $this->fetchRows($desc, $cons);
        $this->assertCount(1, $rows);
        $this->assertSame('42', $rows[0]['lang_code']);
        $this->assertSame('7.5', $rows[0]['definition']);
    }

    /**
     * An array stops at the delegator: nothing is written. (Before the move, an array definition
     * reached the query binding and failed there.)
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testDelegatorIgnoresArrayArguments(): void
    {
        $desc = self::TAG . 'full-array';
        $cons = self::TAG . 'const-full-array';

        $this->legacyInsertLanguageLog($desc, 'xx', $cons, ['not', 'a', 'string']);

        $this->assertCount(0, $this->fetchRows($desc, $cons));
    }

    /**
     * NEW LANGUAGE branch (constant_name === ''): repeating the same call does not create a
     * duplicate row. The row it inserts has NULL in constant_name, not ''.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testLegacyNewLanguageInsertedOnceNotDuplicated(): void
    {
        $desc = self::TAG . 'lang-a';

        $this->legacyInsertLanguageLog($desc, 'xx', '', '');
        $this->legacyInsertLanguageLog($desc, 'xx', '', '');

        $rows = $this->fetchRowsByDescription($desc);
        $this->assertCount(1, $rows);
        $this->assertSame('xx', $rows[0]['lang_code']);
    }

    /**
     * Same case, called on LanguageService directly.
     */
    #[Test]
    public function testServiceNewLanguageInsertedOnceNotDuplicated(): void
    {
        $desc = self::TAG . 'lang-b';

        LanguageService::insertLanguageLog($desc, 'xx', '', '');
        LanguageService::insertLanguageLog($desc, 'xx', '', '');

        $rows = $this->fetchRowsByDescription($desc);
        $this->assertCount(1, $rows);
        $this->assertSame('xx', $rows[0]['lang_code']);
    }

    /**
     * constant_name of the row a new language already has: NULL on a fresh install, '' where the
     * 4.2.1 upgrade made the column NOT NULL.
     *
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function languageRowConstantProvider(): array
    {
        return ['NULL' => [null], 'empty string' => ['']];
    }

    /**
     * NEW LANGUAGE branch: a row that is already in the table counts as the same language.
     */
    #[Test]
    #[DataProvider('languageRowConstantProvider')]
    public function testServiceNewLanguageFindsTheRowAlreadyThere(?string $constant): void
    {
        $desc = self::TAG . 'lang-c';
        $this->insertRow($desc, 'xx', $constant);

        LanguageService::insertLanguageLog($desc, 'xx', '', '');

        $this->assertCount(1, $this->fetchRowsByDescription($desc));
    }

    /**
     * The code comes from the row of the language itself, even when a definition was logged earlier
     * under another code.
     */
    #[Test]
    #[DataProvider('languageRowConstantProvider')]
    public function testCustomLanguageCodeComesFromTheLanguageRow(?string $constant): void
    {
        $desc = self::TAG . 'lang-f';
        $this->insertRow($desc, 'xx', self::TAG . 'const-lang-f');
        $this->insertRow($desc, 'yy', $constant);

        $this->assertSame('yy', LanguageService::customLanguageCode($desc));
    }

    /**
     * Without a row of its own, the language has the code of its definitions; a language that differs
     * only in case does not count.
     */
    #[Test]
    public function testCustomLanguageCodeFallsBackToTheDefinitions(): void
    {
        $desc = self::TAG . 'lang-g';
        $this->insertRow(self::TAG . 'LANG-G', 'yy', null);
        $this->assertNull(LanguageService::customLanguageCode($desc));

        $this->insertRow($desc, 'xx', self::TAG . 'const-lang-g');

        $this->assertSame('xx', LanguageService::customLanguageCode($desc));
    }

    /**
     * NEW LANGUAGE branch: the insert is not suppressed by a definition already logged for the
     * language, by a language that differs only in case, or by another language's row with '' in
     * constant_name.
     */
    #[Test]
    public function testServiceNewLanguageInsertedNextToOtherRows(): void
    {
        $desc = self::TAG . 'lang-d';
        LanguageService::insertLanguageLog($desc, 'xx', self::TAG . 'const-lang-d', 'definition');
        LanguageService::insertLanguageLog(self::TAG . 'LANG-D', 'xx', '', '');
        $this->insertRow(self::TAG . 'lang-e', 'yy', '');

        LanguageService::insertLanguageLog($desc, 'xx', '', '');

        $this->assertCount(2, $this->fetchRowsByDescription($desc));
    }

    /**
     * NEW CONSTANT branch (lang_description === ''): a new constant_name is inserted, and
     * repeating the same call does not create a duplicate row.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testLegacyNewConstantInsertedOnceNotDuplicated(): void
    {
        $cons = self::TAG . 'const-a';

        $this->legacyInsertLanguageLog('', '', $cons, '');
        $this->legacyInsertLanguageLog('', '', $cons, '');

        $rows = $this->fetchRows('', $cons);
        $this->assertCount(1, $rows);
    }

    /**
     * Same case, called on LanguageService directly.
     */
    #[Test]
    public function testServiceNewConstantInsertedOnceNotDuplicated(): void
    {
        $cons = self::TAG . 'const-b';

        LanguageService::insertLanguageLog('', '', $cons, '');
        LanguageService::insertLanguageLog('', '', $cons, '');

        $rows = $this->fetchRows('', $cons);
        $this->assertCount(1, $rows);
    }

    /**
     * NEW CONSTANT branch: the duplicate guard only looks at constant-only rows (empty
     * lang_description), so a full entry for the same constant does not suppress the insert.
     */
    #[Test]
    public function testServiceNewConstantInsertedEvenWhenFullEntryExists(): void
    {
        $desc = self::TAG . 'full-const-g';
        $cons = self::TAG . 'const-g';

        LanguageService::insertLanguageLog($desc, 'xx', $cons, 'definition');
        LanguageService::insertLanguageLog('', '', $cons, '');

        $this->assertCount(1, $this->fetchRows($desc, $cons));
        $this->assertCount(1, $this->fetchRows('', $cons));
    }

    /**
     * FULL ENTRY branch: an identical repeat call (same description, constant and definition)
     * makes no change.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testLegacyFullEntryIdenticalRepeatMakesNoChange(): void
    {
        $desc = self::TAG . 'full-a';
        $cons = self::TAG . 'const-full-a';

        $this->legacyInsertLanguageLog($desc, 'xx', $cons, 'definition one');
        $this->legacyInsertLanguageLog($desc, 'xx', $cons, 'definition one');

        $rows = $this->fetchRows($desc, $cons);
        $this->assertCount(1, $rows);
        $this->assertSame('definition one', $rows[0]['definition']);
    }

    /**
     * Same case, called on LanguageService directly.
     */
    #[Test]
    public function testServiceFullEntryIdenticalRepeatMakesNoChange(): void
    {
        $desc = self::TAG . 'full-b';
        $cons = self::TAG . 'const-full-b';

        LanguageService::insertLanguageLog($desc, 'xx', $cons, 'definition one');
        LanguageService::insertLanguageLog($desc, 'xx', $cons, 'definition one');

        $rows = $this->fetchRows($desc, $cons);
        $this->assertCount(1, $rows);
        $this->assertSame('definition one', $rows[0]['definition']);
    }

    /**
     * FULL ENTRY branch: same description and constant, different definition, updates the
     * existing row's definition rather than inserting a second row.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testLegacyFullEntrySameKeyDifferentDefinitionUpdates(): void
    {
        $desc = self::TAG . 'full-c';
        $cons = self::TAG . 'const-full-c';

        $this->legacyInsertLanguageLog($desc, 'xx', $cons, 'definition one');
        $this->legacyInsertLanguageLog($desc, 'xx', $cons, 'definition two');

        $rows = $this->fetchRows($desc, $cons);
        $this->assertCount(1, $rows);
        $this->assertSame('definition two', $rows[0]['definition']);
    }

    /**
     * Same case, called on LanguageService directly.
     */
    #[Test]
    public function testServiceFullEntrySameKeyDifferentDefinitionUpdates(): void
    {
        $desc = self::TAG . 'full-d';
        $cons = self::TAG . 'const-full-d';

        LanguageService::insertLanguageLog($desc, 'xx', $cons, 'definition one');
        LanguageService::insertLanguageLog($desc, 'xx', $cons, 'definition two');

        $rows = $this->fetchRows($desc, $cons);
        $this->assertCount(1, $rows);
        $this->assertSame('definition two', $rows[0]['definition']);
    }

    /**
     * FULL ENTRY branch: a different description/constant/definition combination is a distinct
     * entry, inserted as its own row.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testLegacyFullEntryDifferentKeyInsertsSeparateRow(): void
    {
        $descA = self::TAG . 'full-e-a';
        $descB = self::TAG . 'full-e-b';
        $cons = self::TAG . 'const-full-e';

        $this->legacyInsertLanguageLog($descA, 'xx', $cons, 'definition one');
        $this->legacyInsertLanguageLog($descB, 'xx', $cons, 'definition two');

        $this->assertCount(1, $this->fetchRows($descA, $cons));
        $this->assertCount(1, $this->fetchRows($descB, $cons));
    }

    /**
     * Same case, called on LanguageService directly.
     */
    #[Test]
    public function testServiceFullEntryDifferentKeyInsertsSeparateRow(): void
    {
        $descA = self::TAG . 'full-f-a';
        $descB = self::TAG . 'full-f-b';
        $cons = self::TAG . 'const-full-f';

        LanguageService::insertLanguageLog($descA, 'xx', $cons, 'definition one');
        LanguageService::insertLanguageLog($descB, 'xx', $cons, 'definition two');

        $this->assertCount(1, $this->fetchRows($descA, $cons));
        $this->assertCount(1, $this->fetchRows($descB, $cons));
    }

    /**
     * The COLLATE utf8mb4_bin comparisons are case-sensitive: a description differing only in
     * case is a distinct entry, not a repeat of the existing one.
     *
     * @deprecated since 8.7.0; delete this test with the .inc.php functions.
     */
    #[Test]
    public function testLegacyCaseSensitivityTreatsCaseDifferenceAsDistinct(): void
    {
        $descLower = self::TAG . 'case-a';
        $descUpper = self::TAG . 'CASE-A';
        $cons = self::TAG . 'const-case-a';

        $this->legacyInsertLanguageLog($descLower, 'xx', $cons, 'definition');
        $this->legacyInsertLanguageLog($descUpper, 'xx', $cons, 'definition');

        $this->assertCount(1, $this->fetchRows($descLower, $cons));
        $this->assertCount(1, $this->fetchRows($descUpper, $cons));
    }

    /**
     * Same case, called on LanguageService directly.
     */
    #[Test]
    public function testServiceCaseSensitivityTreatsCaseDifferenceAsDistinct(): void
    {
        $descLower = self::TAG . 'case-b';
        $descUpper = self::TAG . 'CASE-B';
        $cons = self::TAG . 'const-case-b';

        LanguageService::insertLanguageLog($descLower, 'xx', $cons, 'definition');
        LanguageService::insertLanguageLog($descUpper, 'xx', $cons, 'definition');

        $this->assertCount(1, $this->fetchRows($descLower, $cons));
        $this->assertCount(1, $this->fetchRows($descUpper, $cons));
    }
}
