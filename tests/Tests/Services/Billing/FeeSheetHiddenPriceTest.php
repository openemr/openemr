<?php

/**
 * Database-backed tests of fee sheet saves by a user who may not see prices.
 *
 * The page gives that user an X in place of a price, and no price level when the site has only
 * one. The save has to find the price itself: a saved line keeps the one it has, and a new line
 * gets the schedule price the page used.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\FeeSheet;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../../../../library/FeeSheet.class.php';

final class FeeSheetHiddenPriceTest extends TestCase
{
    // Not a real patient, encounter, code, product or level, so the test owns its rows.
    private const PID = 987660;
    private const ENCOUNTER = 987661;
    private const CODE = 'ZZ903';
    private const DRUG_ID = 987662;
    private const SELECTOR = 'ZZTEST';
    private const LEVEL = 'zztest_level';

    private int $codeId;
    private int $modifierCodeId;
    private mixed $savedAuthUser;
    private bool $savedPercentPricing;

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->savedAuthUser = $session->get('authUser');
        // A user with no permissions, so without acct/bill and acct/disc.
        $session->set('authUser', 'zztest-no-prices');
        $this->savedPercentPricing = OEGlobalsBag::getInstance()->getBoolean('enable_percent_pricing');

        $codeTypeId = QueryUtils::fetchSingleValue("SELECT ct_id FROM code_types WHERE ct_key = 'CPT4'", 'ct_id');
        $this->codeId = QueryUtils::sqlInsert(
            "INSERT INTO codes (code_text, code, code_type, modifier, active) VALUES ('ZZTEST visit', ?, ?, '', 1)",
            [self::CODE, $codeTypeId]
        );
        $this->modifierCodeId = QueryUtils::sqlInsert(
            "INSERT INTO codes (code_text, code, code_type, modifier, active) VALUES ('ZZTEST visit, reading', ?, ?, '26', 1)",
            [self::CODE, $codeTypeId]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO list_options (list_id, option_id, title, seq, is_default, activity) VALUES ('pricelevel', ?, 'ZZTEST', 900, 0, 1)",
            [self::LEVEL]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO form_encounter (date, pid, encounter) VALUES ('2026-12-01', ?, ?)",
            [self::PID, self::ENCOUNTER]
        );
        $this->price($this->codeId, '', 'standard', '50.00');
        $this->price($this->codeId, '', self::LEVEL, '30.00');
        $this->price($this->modifierCodeId, '', 'standard', '15.00');
        $this->price(self::DRUG_ID, self::SELECTOR, 'standard', '20.00');
        $this->price(self::DRUG_ID, self::SELECTOR, self::LEVEL, '12.00');
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO drug_templates (drug_id, selector, quantity) VALUES (?, ?, 10)',
            [self::DRUG_ID, self::SELECTOR]
        );
    }

    protected function tearDown(): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $this->savedAuthUser);
        OEGlobalsBag::getInstance()->set('enable_percent_pricing', $this->savedPercentPricing);
        foreach (
            [
                ['DELETE FROM billing WHERE pid = ?', self::PID],
                ['DELETE FROM form_encounter WHERE pid = ?', self::PID],
                ['DELETE FROM drug_sales WHERE pid = ?', self::PID],
                ['DELETE FROM drug_inventory WHERE drug_id = ?', self::DRUG_ID],
                ['DELETE FROM drug_templates WHERE drug_id = ?', self::DRUG_ID],
                ['DELETE FROM prices WHERE pr_id = ?', self::DRUG_ID],
                ['DELETE FROM prices WHERE pr_id = ?', $this->codeId],
                ['DELETE FROM prices WHERE pr_id = ?', $this->modifierCodeId],
                ['DELETE FROM codes WHERE code = ?', self::CODE],
                ["DELETE FROM list_options WHERE list_id = 'pricelevel' AND title = ?", 'ZZTEST'],
            ] as [$sql, $bind]
        ) {
            QueryUtils::sqlStatementThrowException($sql, [$bind]);
        }
    }

    private function price(int $itemId, string $selector, string $level, string $price): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO prices (pr_id, pr_selector, pr_level, pr_price) VALUES (?, ?, ?, ?)',
            [$itemId, $selector, $level, $price]
        );
    }

    private function level(string $id, int $seq, int $activity, string $notes = ''): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO list_options (list_id, option_id, title, seq, is_default, activity, notes) VALUES ('pricelevel', ?, 'ZZTEST', ?, 0, ?, ?)",
            [$id, $seq, $activity, $notes]
        );
    }

    /**
     * A FeeSheet without its constructor, which needs a patient and an encounter.
     */
    private function feeSheet(string $patientLevel = 'standard'): FeeSheet
    {
        $fs = (new ReflectionClass(FeeSheet::class))->newInstanceWithoutConstructor();
        $fs->pid = self::PID;
        $fs->encounter = self::ENCOUNTER;
        $fs->visit_date = '2026-12-01';
        $fs->patient_pricelevel = $patientLevel;
        return $fs;
    }

    private function savedService(string $fee, int $units, ?string $level): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO billing (date, code_type, code, pid, provider_id, authorized, encounter, billed, activity, units, fee, pricelevel)'
            . " VALUES (NOW(), 'CPT4', ?, ?, 1, 1, ?, 0, 1, ?, ?, ?)",
            [self::CODE, self::PID, self::ENCOUNTER, $units, $fee, $level]
        );
    }

    /**
     * Saves one service line as this user's page posts it, and returns the visit's fees.
     *
     * @param array<string, int|string> $line
     * @return list<mixed>
     */
    private function saveService(array $line, string $patientLevel = 'standard'): array
    {
        $bill = [$line + ['code_type' => 'CPT4', 'code' => self::CODE, 'price' => 'X']];
        $prod = [];
        $this->feeSheet($patientLevel)->save($bill, $prod);
        return QueryUtils::fetchTableColumn(
            'SELECT fee FROM billing WHERE pid = ? AND encounter = ? AND activity = 1',
            'fee',
            [self::PID, self::ENCOUNTER]
        );
    }

    /**
     * @param array<string, string> $posted
     */
    #[DataProvider('savedServices')]
    public function testSavedServiceKeepsItsUnitPrice(string $fee, int $units, string $level, array $posted, string $expected): void
    {
        $id = $this->savedService($fee, $units, $level);

        $this->assertSame([$expected], $this->saveService(['id' => $id] + $posted));
    }

    /**
     * @return array<string, array{string, int, string, array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function savedServices(): array
    {
        return [
            'one price level, so none posted' => ['50.00', 1, '', ['units' => '1'], '50.00'],
            'price set by hand' => ['65.00', 1, '', ['units' => '1'], '65.00'],
            'price set by hand, same level posted' => ['65.00', 1, 'standard', ['units' => '1', 'pricelevel' => 'standard'], '65.00'],
            'no stored level, so the page chose the default' => ['65.00', 1, '', ['units' => '1', 'pricelevel' => 'standard'], '65.00'],
            'fee that does not divide evenly' => ['10.00', 3, '', ['units' => '3'], '10.00'],
            'more units' => ['65.00', 1, '', ['units' => '3'], '195.00'],
            'fewer units' => ['130.00', 2, '', ['units' => '1'], '65.00'],
            'line stored with no units' => ['65.00', 0, '', ['units' => '1'], '65.00'],
            'another level chosen' => ['65.00', 1, 'standard', ['units' => '2', 'pricelevel' => self::LEVEL], '60.00'],
            'another level chosen, none stored' => ['65.00', 1, '', ['units' => '1', 'pricelevel' => self::LEVEL], '30.00'],
            // A visit form (LBF) posts the price it shows and no units.
            'visit form' => ['65.00', 1, '', ['price' => '65'], '65.00'],
            'visit form, two units' => ['130.00', 2, '', ['price' => '65'], '130.00'],
        ];
    }

    public function testVisitFormSaveKeepsTheTotalForAUserWhoSeesPrices(): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', 'admin');
        $id = $this->savedService('130.00', 2, '');

        $this->assertSame(['130.00'], $this->saveService(['id' => $id, 'price' => '65']));
    }

    public function testNewServiceGetsThePatientsLevelWhenNoneIsPosted(): void
    {
        $this->assertSame(['100.00'], $this->saveService(['units' => '2']));
    }

    public function testNewServiceGetsAnotherPatientLevel(): void
    {
        $this->assertSame(['30.00'], $this->saveService(['units' => '1'], self::LEVEL));
    }

    public function testNewServiceGetsThePostedLevel(): void
    {
        $this->assertSame(['30.00'], $this->saveService(['units' => '1', 'pricelevel' => self::LEVEL]));
    }

    public function testNewServiceGetsThePriceOfItsModifier(): void
    {
        $this->assertSame(['15.00'], $this->saveService(['units' => '1', 'mod' => '26']));
    }

    public function testNewServiceWithAModifierThatHasNoPriceOfItsOwn(): void
    {
        $this->assertSame(['50.00'], $this->saveService(['units' => '1', 'mod' => '25']));
    }

    public function testNewServiceWithAModifierWhoseCodeHasNoPrice(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM prices WHERE pr_id = ?', [$this->modifierCodeId]);

        $this->assertSame(['50.00'], $this->saveService(['units' => '1', 'mod' => '26']));
    }

    public function testNewServiceWithAModifierWhoseCodeHasNoPriceAtTheLevel(): void
    {
        $this->assertSame(['30.00'], $this->saveService(['units' => '1', 'mod' => '26', 'pricelevel' => self::LEVEL]));
    }

    public function testNewServiceWithAModifierWhoseCodeIsInactive(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE codes SET active = 0 WHERE id = ?', [$this->modifierCodeId]);

        $this->assertSame(['50.00'], $this->saveService(['units' => '1', 'mod' => '26']));
    }

    public function testNewServiceWithAModifierPricedAtZero(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE prices SET pr_price = '0.00' WHERE pr_id = ?", [$this->modifierCodeId]);

        $this->assertSame(['0.00'], $this->saveService(['units' => '1', 'mod' => '26']));
    }

    public function testChangingThePatientsLevelRepricesALineWithANullLevel(): void
    {
        $id = $this->savedService('65.00', 1, null);
        $fs = $this->feeSheet();
        $bill = [['id' => $id, 'code_type' => 'CPT4', 'code' => self::CODE, 'price' => 'X', 'units' => '1', 'pricelevel' => self::LEVEL]];
        $prod = [];

        // The page updates the patient first, then saves the lines.
        $fs->updatePriceLevel(self::LEVEL);
        $fs->save($bill, $prod);

        $this->assertSame('30.00', QueryUtils::fetchSingleValue('SELECT fee FROM billing WHERE id = ?', 'fee', [$id]));
    }

    public function testVisitFormSaveKeepsTheStoredUnits(): void
    {
        $id = $this->savedService('130.00', 2, '');

        $this->assertSame(['130.00'], $this->saveService(['id' => $id, 'price' => '65']));
        $this->assertEquals(2, QueryUtils::fetchSingleValue('SELECT units FROM billing WHERE id = ?', 'units', [$id]));
    }

    public function testSavedServiceWithANullLevelShowedThePatientsLevel(): void
    {
        $id = $this->savedService('65.00', 1, null);

        $this->assertSame(['65.00'], $this->saveService(['id' => $id, 'units' => '1', 'pricelevel' => self::LEVEL], self::LEVEL));
    }

    public function testNewServiceAtAPercentageLevel(): void
    {
        OEGlobalsBag::getInstance()->set('enable_percent_pricing', true);
        QueryUtils::sqlStatementThrowException(
            "UPDATE list_options SET notes = '20%' WHERE list_id = 'pricelevel' AND option_id = ?",
            [self::LEVEL]
        );

        // 20% off the first level's 50.00, not the level's own 30.00.
        $this->assertSame(['40.00'], $this->saveService(['units' => '1', 'pricelevel' => self::LEVEL]));
    }

    public function testPercentageLevelIgnoresAnInactiveFirstLevel(): void
    {
        OEGlobalsBag::getInstance()->set('enable_percent_pricing', true);
        $this->level('zztest_retired', -900, 0);
        $this->price($this->codeId, '', 'zztest_retired', '100.00');
        $this->level('zztest_percent', 901, 1, '20%');

        // 20% off the 50.00 of the first level the page lists, not the retired level's 100.00.
        $this->assertSame(['40.00'], $this->saveService(['units' => '1', 'pricelevel' => 'zztest_percent']));
    }

    public function testPercentageLevelIgnoresAFirstLevelWithNoPriceForTheItem(): void
    {
        OEGlobalsBag::getInstance()->set('enable_percent_pricing', true);
        $this->level('zztest_unpriced', -900, 1);
        $this->level('zztest_percent', 901, 1, '20%');

        $this->assertSame(['40.00'], $this->saveService(['units' => '1', 'pricelevel' => 'zztest_percent']));
    }

    public function testLevelThatIsNoLongerActiveKeepsItsPrice(): void
    {
        $this->level('zztest_retired', 901, 0);
        $this->price($this->codeId, '', 'zztest_retired', '100.00');

        $this->assertSame(['100.00'], $this->saveService(['units' => '1'], 'zztest_retired'));
    }

    public function testServiceAtALevelNamedZero(): void
    {
        $this->level('0', 901, 1);
        $this->price($this->codeId, '', '0', '25.00');

        $this->assertSame(['25.00'], $this->saveService(['units' => '1', 'pricelevel' => '0']));
        $this->assertSame('0', QueryUtils::fetchSingleValue(
            'SELECT pricelevel FROM billing WHERE pid = ? AND encounter = ? AND activity = 1',
            'pricelevel',
            [self::PID, self::ENCOUNTER]
        ));
    }

    public function testProductPriceAtALevelNamedZero(): void
    {
        $this->level('0', 901, 1);
        $this->price(self::DRUG_ID, self::SELECTOR, '0', '8.00');

        $this->assertEquals(8, $this->feeSheet()->getPrice('0', 'PROD', (string) self::DRUG_ID, self::SELECTOR));
    }

    public function testPatientLevelNamedZeroPricesALineWithNoLevel(): void
    {
        $this->level('0', 901, 1);
        $this->price($this->codeId, '', '0', '25.00');
        $fs = $this->feeSheet();

        $fs->updatePriceLevel('0');

        $this->assertSame('0', $fs->getPriceLevel());
        $this->assertEquals(25, $fs->getPrice('', 'CPT4', self::CODE));
    }

    public function testBlankPostedLevelKeepsThePatientsLevel(): void
    {
        $fs = $this->feeSheet(self::LEVEL);

        $fs->updatePriceLevel('');

        $this->assertSame(self::LEVEL, $fs->getPriceLevel());
    }

    /**
     * The template holds 10 inventory units, so the two sold are 20 in stock.
     *
     * @param array<string, string> $posted
     */
    #[DataProvider('savedProducts')]
    public function testSavedProductKeepsItsUnitPrice(array $posted, string $expected): void
    {
        $inventoryId = QueryUtils::sqlInsert(
            "INSERT INTO drug_inventory (drug_id, warehouse_id, on_hand) VALUES (?, 'onsite', 100)",
            [self::DRUG_ID]
        );
        $saleId = QueryUtils::sqlInsert(
            'INSERT INTO drug_sales (drug_id, inventory_id, pid, encounter, sale_date, quantity, fee, pricelevel, selector)'
            . " VALUES (?, ?, ?, ?, '2026-12-01', 20, '50.00', 'standard', ?)",
            [self::DRUG_ID, $inventoryId, self::PID, self::ENCOUNTER, self::SELECTOR]
        );
        $bill = [];
        $prod = [$posted + ['drug_id' => (string) self::DRUG_ID, 'selector' => self::SELECTOR, 'sale_id' => (string) $saleId, 'price' => 'X']];

        $this->feeSheet()->save($bill, $prod);

        $this->assertSame($expected, QueryUtils::fetchSingleValue('SELECT fee FROM drug_sales WHERE sale_id = ?', 'fee', [$saleId]));
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function savedProducts(): array
    {
        return [
            'no level posted' => [['units' => '2'], '50.00'],
            'same level posted' => [['units' => '2', 'pricelevel' => 'standard'], '50.00'],
            'more units' => [['units' => '3'], '75.00'],
            'another level chosen' => [['units' => '2', 'pricelevel' => self::LEVEL], '24.00'],
        ];
    }

    public function testNewProductPriceUsesThePatientsLevelWhenNoneIsPosted(): void
    {
        $this->assertEquals(20, $this->feeSheet()->getPrice('', 'PROD', (string) self::DRUG_ID, self::SELECTOR));
    }
}
