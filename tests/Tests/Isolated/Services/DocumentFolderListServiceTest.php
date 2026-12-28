<?php

/**
 * Isolated tests for DocumentFolderListService: the folders the user may open, their paths and the document query.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\DocumentFolderListService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentFolderListServiceTest extends TestCase
{
    /**
     * Folders: 1 root, 2 Studies > 3 Lab Report, 4 Restricted > 5 Notes (Notes itself is open to the user).
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(): array
    {
        return [
            ['id' => '1', 'name' => 'Categories', 'parent' => '0', 'aco_spec' => 'patients|docs'],
            ['id' => '2', 'name' => 'Studies', 'parent' => '1', 'aco_spec' => 'patients|docs'],
            ['id' => '3', 'name' => 'Lab Report', 'parent' => '2', 'aco_spec' => 'patients|docs'],
            ['id' => '4', 'name' => 'Restricted', 'parent' => '1', 'aco_spec' => 'admin|super'],
            ['id' => '5', 'name' => 'Notes', 'parent' => '4', 'aco_spec' => 'patients|docs'],
        ];
    }

    private static function service(): DocumentFolderListService
    {
        return new DocumentFolderListService(
            static fn (string $acoSpec): bool => $acoSpec !== 'admin|super',
            static fn (string $name): string => strtoupper($name),
        );
    }

    public function testRootAndFoldersTheUserCannotOpenAreNotListed(): void
    {
        $result = self::service()->foldersFromRows(self::rows());

        $this->assertSame([2, 3, 5], array_column($result['categories'], 'id'));
        $this->assertSame([2 => true, 3 => true, 5 => true], $result['accessible']);
    }

    public function testNamesAreTranslatedAndPathsJoinTheParents(): void
    {
        $result = self::service()->foldersFromRows(self::rows());

        $this->assertSame('LAB REPORT', $result['categories'][1]['name']);
        $this->assertSame("STUDIES \u{203A} LAB REPORT", $result['categories'][1]['path']);
        $this->assertSame(2, $result['categories'][1]['parent']);
    }

    public function testAPathLeavesOutAParentTheUserCannotOpen(): void
    {
        $result = self::service()->foldersFromRows(self::rows());

        $this->assertSame('NOTES', $result['categories'][2]['path'], 'the name of the restricted parent must not appear');
    }

    public function testAFolderBelowARestrictedOneIsListedUnderTheNearestFolderTheUserCanOpen(): void
    {
        $result = self::service()->foldersFromRows(self::rows());

        // Notes sits below "Restricted": it is listed at the top, not below a folder the browser does not know.
        $this->assertSame(0, $result['categories'][2]['parent']);
        $this->assertSame(2, $result['categories'][1]['parent']);

        $rows = self::rows();
        $rows[] = ['id' => '6', 'name' => 'Deep', 'parent' => '3', 'aco_spec' => 'admin|super'];
        $rows[] = ['id' => '7', 'name' => 'Deeper', 'parent' => '6', 'aco_spec' => 'patients|docs'];
        $result = self::service()->foldersFromRows($rows);
        $this->assertSame([2, 3, 5, 7], array_column($result['categories'], 'id'));
        $this->assertSame(3, $result['categories'][3]['parent']);
    }

    public function testRestrictedFoldersAndRootsAreReportedForTheDocumentCheck(): void
    {
        $result = self::service()->foldersFromRows(self::rows());

        $this->assertSame([4 => true], $result['restricted']);
        $this->assertSame([1 => true], $result['roots']);
    }

    public function testTheHideKeyIsTheLowerCaseNameBeforeTranslation(): void
    {
        $result = self::service()->foldersFromRows(self::rows());

        $this->assertSame('studies', $result['categories'][0]['hide_key']);
        $this->assertSame('STUDIES', $result['categories'][0]['name']);
    }

    public function testACircularParentChainEndsInsteadOfLooping(): void
    {
        $rows = [
            ['id' => '1', 'name' => 'Categories', 'parent' => '0', 'aco_spec' => 'patients|docs'],
            ['id' => '2', 'name' => 'A', 'parent' => '3', 'aco_spec' => 'patients|docs'],
            ['id' => '3', 'name' => 'B', 'parent' => '2', 'aco_spec' => 'patients|docs'],
        ];

        $result = self::service()->foldersFromRows($rows);

        $this->assertCount(2, $result['categories']);
        $this->assertNotSame('', $result['categories'][0]['path']);
    }

    public function testDocumentQueryOfAPatientBindsThePid(): void
    {
        $query = self::service()->documentQuery('7');

        $this->assertNotNull($query);
        $this->assertSame([7], $query['binds']);
        $this->assertStringContainsString('d.`foreign_id` = ?', $query['sql']);
        $this->assertStringContainsString('d.`deleted` = 0', $query['sql']);
        $this->assertCount(substr_count($query['sql'], '?'), $query['binds']);
    }

    public function testDocumentQueryOfNoPatientBindsNothing(): void
    {
        $query = self::service()->documentQuery('0');

        $this->assertNotNull($query);
        $this->assertSame([], $query['binds']);
        $this->assertStringContainsString('d.`foreign_id` IS NULL', $query['sql']);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noPatientIdProvider(): array
    {
        return [
            'zero' => ['0', true],
            'double zero, the id of New Documents' => ['00', true],
            'many zeros' => ['000', true],
            'zero with a fraction' => ['0.0', false],
            'a fraction' => ['7.5', false],
            'hexadecimal' => ['0x0', false],
            'signed' => ['-0', false],
            'a patient' => ['7', false],
            'a patient with a leading zero' => ['07', false],
            'empty' => ['', false],
            'not a number' => ['abc', false],
            'a number followed by text' => ['7 OR 1=1', false],
        ];
    }

    #[DataProvider('noPatientIdProvider')]
    public function testIsNoPatientUsesTheRuleOfTheDocumentQuery(string $patientId, bool $expected): void
    {
        $this->assertSame($expected, DocumentFolderListService::isNoPatient($patientId));
        $query = self::service()->documentQuery($patientId);
        $listsNoPatient = $query !== null && str_contains($query['sql'], 'IS NULL');
        $this->assertSame($expected, $listsNoPatient);
    }

    public function testDocumentQueryRefusesAnIdThatIsNotAWholeNumber(): void
    {
        $this->assertNull(self::service()->documentQuery('7 OR 1=1'));
        $this->assertNull(self::service()->documentQuery('7.5'));
        $this->assertNull(self::service()->documentQuery(''));
    }
}
