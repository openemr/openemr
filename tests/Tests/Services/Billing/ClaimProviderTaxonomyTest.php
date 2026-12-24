<?php

/**
 * Database tests for the taxonomy code a claim sends for the rendering provider: the primary taxonomy of the
 * provider, or the code the visit was done under when the provider has additional codes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\Claim;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class ClaimProviderTaxonomyTest extends TestCase
{
    private const PID = 99990071;
    private const ENC = 99990171;
    private const PAYER = 99990081;
    private const PROVIDER = 99990091;
    private const OTHER_PROVIDER = 99990092;
    private const PRIMARY = '207Q00000X';
    private const EXTRA = '207RC0000X';
    private const OTHER_PRIMARY = '363L00000X';

    protected function setUp(): void
    {
        $this->cleanUp();

        $facilityId = $this->firstId('facility');

        $this->insert(
            "INSERT INTO users (id, username, active, authorized, taxonomy) VALUES (?, 'zq-claim-tax-a', 1, 1, ?), (?, 'zq-claim-tax-b', 1, 1, ?)",
            [self::PROVIDER, self::PRIMARY, self::OTHER_PROVIDER, self::OTHER_PRIMARY]
        );
        $this->insert(
            'INSERT INTO users_taxonomy (user_id, taxonomy, seq) VALUES (?, ?, 0)',
            [self::PROVIDER, self::EXTRA]
        );
        $this->insert('INSERT INTO insurance_companies (id, name, cms_id) VALUES (?, ?, ?)', [self::PAYER, 'TEST TAXONOMY PAYER', 'TT001']);
        $this->insert(
            "INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, date) VALUES (?, ?, 'JANE', 'TESTPATIENT', '1950-01-01', 'Female', NOW())",
            [self::PID, (string) self::PID]
        );
        $this->insert(
            "INSERT INTO insurance_data (pid, type, provider, policy_number, date, subscriber_relationship) VALUES (?, 'primary', ?, 'TAX123', '2020-01-01', 'self')",
            [self::PID, self::PAYER]
        );
        $this->insert(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, provider_id) VALUES (?, ?, '2026-09-01', 'test', ?, ?)",
            [self::PID, self::ENC, $facilityId, self::PROVIDER]
        );
        // One line by the encounter's provider and one by another provider.
        $this->insert(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, payer_id) " .
            "VALUES (NOW(), 'CPT4', '99213', ?, ?, ?, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', ?), " .
            "(NOW(), 'CPT4', '99214', ?, ?, ?, 1, 'Default', 1, 1, 0, 1, 150.00, 'Office visit', ?)",
            [self::PID, self::ENC, self::PROVIDER, self::PAYER, self::PID, self::ENC, self::OTHER_PROVIDER, self::PAYER]
        );
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testWithNoChoiceTheProvidersPrimaryIsSent(): void
    {
        $this->assertSame(self::PRIMARY, $this->claim()->providerTaxonomy());
    }

    public function testAValidChoiceIsSent(): void
    {
        $this->chooseForTheVisit(self::EXTRA);

        $this->assertSame(self::EXTRA, $this->claim()->providerTaxonomy());
    }

    public function testChoosingThePrimaryItselfSendsThePrimary(): void
    {
        $this->chooseForTheVisit(self::PRIMARY);

        $this->assertSame(self::PRIMARY, $this->claim()->providerTaxonomy());
    }

    public function testAStaleChoiceTheProviderNoLongerHoldsFallsBackToThePrimary(): void
    {
        $this->chooseForTheVisit('208D00000X');

        $this->assertSame(self::PRIMARY, $this->claim()->providerTaxonomy());
    }

    public function testALineByAnotherProviderKeepsThatProvidersOwnCode(): void
    {
        $this->chooseForTheVisit(self::EXTRA);
        $claim = $this->claim();

        // Line 0 is by the encounter's provider, line 1 by the other provider.
        $this->assertSame(self::EXTRA, $claim->providerTaxonomy(0));
        $this->assertSame(self::OTHER_PRIMARY, $claim->providerTaxonomy(1));
    }

    public function testAProviderWithNoPrimaryCanStillSendAnAdditionalCode(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE users SET taxonomy = '' WHERE id = ?", [self::PROVIDER]);
        $this->chooseForTheVisit(self::EXTRA);

        $this->assertSame(self::EXTRA, $this->claim()->providerTaxonomy());
    }

    public function testAProviderWithNoPrimaryAndNoChoiceSendsTheDefault(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE users SET taxonomy = '' WHERE id = ?", [self::PROVIDER]);

        $this->assertSame('207Q00000X', $this->claim()->providerTaxonomy());
    }

    private function claim(): Claim
    {
        return new Claim(self::PID, self::ENC, false);
    }

    private function chooseForTheVisit(string $code): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE form_encounter SET provider_taxonomy = ? WHERE pid = ? AND encounter = ?',
            [$code, self::PID, self::ENC]
        );
    }

    private function firstId(string $table): int
    {
        $id = QueryUtils::fetchSingleValue("SELECT id FROM `$table` ORDER BY id LIMIT 1", 'id');
        if (!is_numeric($id)) {
            throw new \RuntimeException("No row in $table to build the test encounter with");
        }
        return (int) $id;
    }

    /**
     * @param list<int|string|null> $binds
     */
    private function insert(string $sql, array $binds): void
    {
        QueryUtils::sqlStatementThrowException($sql, $binds);
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id = ?', [self::PAYER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users_taxonomy WHERE user_id IN (?, ?)', [self::PROVIDER, self::OTHER_PROVIDER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id IN (?, ?)', [self::PROVIDER, self::OTHER_PROVIDER]);
    }
}
