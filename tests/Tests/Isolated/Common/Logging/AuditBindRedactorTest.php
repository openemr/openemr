<?php

/**
 * Social security numbers in an audit comment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Logging\AuditBindRedactor;
use PHPUnit\Framework\TestCase;

final class AuditBindRedactorTest extends TestCase
{
    public function testAWriteEncryptsTheNumberAndASearchRedactsIt(): void
    {
        $crypto = $this->crypto();
        $written = AuditBindRedactor::comment(
            "UPDATE patient_data SET ssn = ? WHERE id = ?",
            ['123-45-6789', 4],
            $crypto
        );
        $this->assertStringContainsString("{ssn}cipher:123-45-6789{/ssn}", $written);
        $this->assertStringContainsString("'4'", $written);
        $this->assertStringNotContainsString('123-45-6789', str_replace('{ssn}cipher:123-45-6789{/ssn}', '', $written));

        $searched = AuditBindRedactor::comment(
            "SELECT ssn FROM patient_data WHERE id = ?",
            ['123-45-6789'],
            $crypto
        );
        $this->assertStringContainsString("'[redacted]'", $searched);
        $this->assertStringNotContainsString('123-45-6789', $searched);
    }

    public function testEncryptionFailureStillWritesTheComment(): void
    {
        $crypto = $this->crypto(fail: true);
        $written = AuditBindRedactor::comment(
            "INSERT INTO patient_data (ssn) VALUES (?)",
            ['123456789'],
            $crypto
        );
        $this->assertStringContainsString("'[redacted]'", $written);
        $this->assertStringContainsString('INSERT INTO patient_data', $written);
    }

    public function testSubscriberSsIsTheSameColumn(): void
    {
        $crypto = $this->crypto();
        $written = AuditBindRedactor::comment(
            "UPDATE insurance_data SET subscriber_ss = ? WHERE id = ?",
            ['123 45 6789', 9],
            $crypto
        );
        $this->assertStringContainsString('{ssn}cipher:123 45 6789{/ssn}', $written);
    }

    public function testAStatementWithoutThatColumnKeepsTheBind(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET fname = ? WHERE id = ?',
            ['Ada', 4],
            $this->crypto()
        );
        $this->assertStringContainsString("'Ada'", $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAnEmptyBindListStillHidesALiteral(): void
    {
        $written = AuditBindRedactor::comment(
            "UPDATE patient_data SET ssn = '123-45-6789' WHERE id = 4",
            [],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString("'123-45-6789'", $written);
    }

    public function testABacktickedInsuranceInsertEncryptsOnlyTheSubscriberNumber(): void
    {
        $written = AuditBindRedactor::comment(
            "INSERT INTO `insurance_data` SET `subscriber_lname` = ?, `subscriber_ss` = ?, `pid` = ?",
            ['Ada', '123-45-6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123-45-6789{/ssn}', $written);
        $this->assertStringContainsString("'Ada'", $written);
        $this->assertStringContainsString("'4'", $written);
        $this->assertStringNotContainsString('123-45-6789', str_replace('{ssn}cipher:123-45-6789{/ssn}', '', $written));
    }

    public function testAnUnquotedNumberIsNotLeftInTheStatement(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = 123456789 WHERE id = 4',
            [],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123456789{/ssn}', $written);
        $this->assertStringNotContainsString('123456789', str_replace('{ssn}cipher:123456789{/ssn}', '', $written));
    }

    public function testADottedNumberIsTheSameShape(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ssn = ? WHERE id = ?',
            ['123.45.6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123.45.6789{/ssn}', $written);
    }

    public function testACommentBeforeTheVerbIsStillAWrite(): void
    {
        $written = AuditBindRedactor::comment(
            '/* keep */ UPDATE patient_data SET ssn = ? WHERE id = ?',
            ['123-45-6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAFloatBindStaysQuoted(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ssn = ? WHERE id = ?',
            [123456789.0, 4],
            $this->crypto()
        );
        $this->assertStringContainsString("'123456789'", $written);
        $this->assertStringNotContainsString('{ssn}', $written);
    }

    public function testTheViewerShowsTheNumberOnlyWhenAllowed(): void
    {
        $crypto = $this->crypto();
        $comment = AuditBindRedactor::comment(
            'UPDATE patient_data SET ssn = ? WHERE id = ?',
            ['123-45-6789', 4],
            $crypto
        );
        $shown = AuditBindRedactor::reveal($comment, $crypto, true);
        $this->assertStringContainsString('123-45-6789', $shown);
        $this->assertStringNotContainsString('{ssn}', $shown);
        $hidden = AuditBindRedactor::reveal($comment, $crypto, false);
        $this->assertStringContainsString('[redacted]', $hidden);
        $this->assertStringNotContainsString('123-45-6789', $hidden);
    }

    private function crypto(bool $fail = false): CryptoInterface
    {
        $crypto = $this->createMock(CryptoInterface::class);
        if ($fail) {
            $crypto->method('encryptForDatabase')->willThrowException(new CryptoGenException('no'));
        } else {
            $crypto->method('encryptForDatabase')->willReturnCallback(
                static fn (?string $value): string => 'cipher:' . ($value ?? '')
            );
            $crypto->method('decryptFromDatabase')->willReturnCallback(
                static fn (?string $value): string => substr((string) $value, 7)
            );
        }

        return $crypto;
    }

    public function testAnEscapedQuoteDoesNotHideTheNumberAfterIt(): void
    {
        $written = AuditBindRedactor::comment(
            "UPDATE patient_data SET note = 'O\\'Brien', ss = 123456789 WHERE id = 4",
            [],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123456789{/ssn}', $written);
        $this->assertStringNotContainsString(
            '123456789',
            str_replace('{ssn}cipher:123456789{/ssn}', '', $written)
        );
    }

    public function testADashCommentBeforeTheVerbIsStillAWrite(): void
    {
        $written = AuditBindRedactor::comment(
            "-- import\nUPDATE patient_data SET ssn = ? WHERE id = ?",
            ['123-45-6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAWithUpdateIsStillAWrite(): void
    {
        $written = AuditBindRedactor::comment(
            'WITH cte AS (SELECT 1) UPDATE patient_data SET ss = 123456789 WHERE id = 4',
            [],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123456789{/ssn}', $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAMarkedNumberIsStillEncrypted(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE id = ?',
            ['{ssn}123-45-6789{/ssn}', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:123-45-6789{/ssn}', $written);
    }
}
