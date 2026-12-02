<?php

/**
 * Database tests for saving a decision support intervention's source
 * attributes: all of a save's changes commit together or not at all, and
 * inside a caller's transaction they are undone with it. Also narrowing an
 * attribute row read back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use ADODB_mysqli_log;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\DecisionSupportInterventionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecisionSupportInterventionServiceTest extends TestCase
{
    /** No client row is needed: dsi_source_attributes has no foreign key to oauth_clients. */
    private const CLIENT_ID = 'dsi-attribute-transaction-test';

    private const DEVELOPER = 'predictive_details_developer';

    private const FUNDING = 'predictive_details_funding';

    private const ROW = [
        'list_id' => 'dsi_predictive_source_attributes',
        'option_id' => 'predictive_details_developer',
        'title' => 'Developer',
        'seq' => '10',
        'id' => '7',
        'client_id' => 'client',
        'source_value' => 'Acme',
    ];

    protected function setUp(): void
    {
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testASaveAddsChangesAndRemovesAttributes(): void
    {
        $service = new DecisionSupportInterventionService();
        $service->updatePredictiveDSIAttributes(self::CLIENT_ID, 1, [
            ['name' => self::DEVELOPER, 'value' => 'Developer'],
            ['name' => self::FUNDING, 'value' => 'Funding'],
        ]);
        $this->assertSame([self::DEVELOPER => 'Developer', self::FUNDING => 'Funding'], $this->stored());

        $service->updatePredictiveDSIAttributes(self::CLIENT_ID, 1, [
            ['name' => self::DEVELOPER, 'value' => 'Another developer'],
        ]);
        $this->assertSame([self::DEVELOPER => 'Another developer'], $this->stored());
    }

    public function testAFailedSaveChangesNothing(): void
    {
        $service = new DecisionSupportInterventionService();
        $service->updatePredictiveDSIAttributes(self::CLIENT_ID, 1, [
            ['name' => self::DEVELOPER, 'value' => 'Developer'],
        ]);

        $caught = null;
        try {
            // The new attribute is added first, then changing the existing one
            // fails, because a change needs the user who made it.
            $service->updatePredictiveDSIAttributes(self::CLIENT_ID, 0, [
                ['name' => self::FUNDING, 'value' => 'Funding'],
                ['name' => self::DEVELOPER, 'value' => 'Another developer'],
            ]);
        } catch (\InvalidArgumentException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(\InvalidArgumentException::class, $caught);
        $this->assertSame([self::DEVELOPER => 'Developer'], $this->stored());
        $this->assertSame(0, self::database()->transactionDepth(), 'no transaction is left open');
    }

    public function testAnAttributeWithoutAStringNameAndValueIsRejected(): void
    {
        $service = new DecisionSupportInterventionService();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Each DSI attribute needs a string name and value');
        try {
            $service->updatePredictiveDSIAttributes(self::CLIENT_ID, 1, [
                ['name' => self::DEVELOPER, 'value' => 'Developer'],
                ['name' => self::FUNDING],
            ]);
        } finally {
            $this->assertSame([], $this->stored());
        }
    }

    public function testASaveInsideATransactionIsUndoneWithIt(): void
    {
        $service = new DecisionSupportInterventionService();
        $caught = null;
        try {
            QueryUtils::inTransaction(function () use ($service): never {
                $service->updatePredictiveDSIAttributes(self::CLIENT_ID, 1, [
                    ['name' => self::DEVELOPER, 'value' => 'Developer'],
                ]);
                throw new \RuntimeException('the registration failed');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame('the registration failed', $caught->getMessage());
        $this->assertSame([], $this->stored());
    }

    public function testKeepsTheAttributeColumns(): void
    {
        $this->assertSame(
            [
                'id' => '7',
                'list_id' => 'dsi_predictive_source_attributes',
                'option_id' => 'predictive_details_developer',
                'title' => 'Developer',
                'source_value' => 'Acme',
            ],
            DecisionSupportInterventionService::attributeFromRow(self::ROW)
        );
    }

    public function testAnAttributeNotYetSavedHasNoIdOrValue(): void
    {
        $attribute = DecisionSupportInterventionService::attributeFromRow(
            ['id' => null, 'source_value' => null] + self::ROW
        );

        $this->assertNull($attribute['id']);
        $this->assertNull($attribute['source_value']);
    }

    public function testAnIntegerIdIsKept(): void
    {
        $this->assertSame(7, DecisionSupportInterventionService::attributeFromRow(['id' => 7] + self::ROW)['id']);
    }

    /**
     * @param array<mixed> $row
     */
    #[DataProvider('unexpectedRows')]
    public function testRejectsAnUnexpectedRow(array $row): void
    {
        $this->expectException(\UnexpectedValueException::class);
        DecisionSupportInterventionService::attributeFromRow($row);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unexpectedRows(): iterable
    {
        yield 'id' => [['id' => 1.5] + self::ROW];
        yield 'list id' => [['list_id' => null] + self::ROW];
        yield 'option id' => [['option_id' => 3] + self::ROW];
        yield 'title' => [['title' => null] + self::ROW];
        yield 'source value' => [['source_value' => 3] + self::ROW];
    }

    /**
     * @return array<string, string> the client's stored attributes, by option id
     */
    private function stored(): array
    {
        $stored = [];
        foreach (
            QueryUtils::fetchRecords(
                'SELECT `option_id`, `source_value` FROM `dsi_source_attributes` WHERE `client_id` = ? ORDER BY `option_id`',
                [self::CLIENT_ID]
            ) as $row
        ) {
            $this->assertIsString($row['option_id']);
            $this->assertIsString($row['source_value']);
            $stored[$row['option_id']] = $row['source_value'];
        }
        return $stored;
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `dsi_source_attributes` WHERE `client_id` = ?', [self::CLIENT_ID]);
    }

    private static function database(): ADODB_mysqli_log
    {
        $adodb = OEGlobalsBag::getInstance()->get('adodb');
        $database = is_array($adodb) ? ($adodb['db'] ?? null) : null;
        self::assertInstanceOf(ADODB_mysqli_log::class, $database);
        return $database;
    }
}
