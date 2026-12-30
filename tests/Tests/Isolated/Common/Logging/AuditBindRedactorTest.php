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
        $this->assertStringContainsString("{ssn}cipher:audit-ssn:123-45-6789{/ssn}", $written);
        $this->assertStringContainsString("'4'", $written);
        $this->assertStringNotContainsString('123-45-6789', str_replace('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', '', $written));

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
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123 45 6789{/ssn}', $written);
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
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString("'123-45-6789'", $written);
    }

    public function testABacktickedInsuranceInsertEncryptsOnlyTheSubscriberNumber(): void
    {
        $written = AuditBindRedactor::comment(
            "INSERT INTO `insurance_data` SET `subscriber_lname` = ?, `subscriber_ss` = ?, `pid` = ?",
            ['Ada', '123-45-6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $written);
        $this->assertStringContainsString("'Ada'", $written);
        $this->assertStringContainsString("'4'", $written);
        $this->assertStringNotContainsString('123-45-6789', str_replace('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', '', $written));
    }

    public function testAnUnquotedNumberIsNotLeftInTheStatement(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = 123456789 WHERE id = 4',
            [],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123456789{/ssn}', $written);
        $this->assertStringNotContainsString('123456789', str_replace('{ssn}cipher:audit-ssn:123456789{/ssn}', '', $written));
    }

    public function testADottedNumberIsTheSameShape(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ssn = ? WHERE id = ?',
            ['123.45.6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123.45.6789{/ssn}', $written);
    }

    public function testACommentBeforeTheVerbIsStillAWrite(): void
    {
        $written = AuditBindRedactor::comment(
            '/* keep */ UPDATE patient_data SET ssn = ? WHERE id = ?',
            ['123-45-6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAFloatBindOnSsnIsEncrypted(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ssn = ? WHERE id = ?',
            [123456789.0, 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123456789{/ssn}', $written);
        $this->assertStringNotContainsString("'123456789'", $written);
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
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123456789{/ssn}', $written);
        $this->assertStringNotContainsString(
            '123456789',
            str_replace('{ssn}cipher:audit-ssn:123456789{/ssn}', '', $written)
        );
    }

    public function testADashCommentBeforeTheVerbIsStillAWrite(): void
    {
        $written = AuditBindRedactor::comment(
            "-- import\nUPDATE patient_data SET ssn = ? WHERE id = ?",
            ['123-45-6789', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAWithUpdateIsStillAWrite(): void
    {
        $written = AuditBindRedactor::comment(
            'WITH cte AS (SELECT 1) UPDATE patient_data SET ss = 123456789 WHERE id = 4',
            [],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123456789{/ssn}', $written);
        $this->assertStringNotContainsString('[redacted]', $written);
    }

    public function testAMarkedNumberIsStillEncrypted(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE id = ?',
            ['{ssn}123-45-6789{/ssn}', 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $written);
    }

    public function testReadRedactsAllBindsWhenSensitiveColumnIsNamed(): void
    {
        $comment = AuditBindRedactor::comment(
            'SELECT id FROM patient_data WHERE ss = ? AND pid = ?',
            ['123456789', 42],
            $this->crypto()
        );

        $this->assertSame("SELECT id FROM patient_data WHERE ss = ? AND pid = ? ('[redacted]','[redacted]')", $comment);
    }

    public function testCteReadWithUpdateWordInsideLiteralIsTreatedAsRead(): void
    {
        $comment = AuditBindRedactor::comment(
            "WITH c AS (SELECT 'update') SELECT ss FROM patient_data WHERE ss = ?",
            ['123-45-6789'],
            $this->crypto()
        );

        $this->assertStringContainsString("'[redacted]'", $comment);
        $this->assertStringNotContainsString('{ssn}', $comment);
        $this->assertStringNotContainsString('123-45-6789', $comment);
    }

    public function testSensitiveColumnInsideLiteralOrCommentDoesNotTriggerRedaction(): void
    {
        $comment = AuditBindRedactor::comment(
            "SELECT pid FROM patient_data WHERE note = 'ssn' /* subscriber_ss */ AND pid = ?",
            [123456789],
            $this->crypto()
        );

        $this->assertStringContainsString("'123456789'", $comment);
        $this->assertStringNotContainsString('[redacted]', $comment);
    }

    public function testLikeLiteralWithEmbeddedSsnIsRedacted(): void
    {
        $comment = AuditBindRedactor::comment(
            "SELECT pid FROM patient_data WHERE ss LIKE '%123-45-6789%'",
            [],
            $this->crypto()
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'%[redacted]%'", $comment);
    }

    public function testLikeBindWithEmbeddedSsnIsRedactedOnRead(): void
    {
        $comment = AuditBindRedactor::comment(
            'SELECT pid FROM patient_data WHERE ss LIKE ?',
            ['%123-45-6789%'],
            $this->crypto()
        );

        $this->assertStringNotContainsString('123-45-6789', $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
    }

    public function testNestedSsnMarkersAreStrippedAndEncrypted(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE id = ?',
            ['{ssn}{ssn}123-45-6789{/ssn}{/ssn}', 4],
            $this->crypto()
        );

        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $written);
        $this->assertStringNotContainsString('{ssn}{ssn}', $written);
    }

    public function testEmbeddedSsnInLongerWriteBindIsEncrypted(): void
    {
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE id = ?',
            ['Patient SSN: 123-45-6789 on file', 4],
            $this->crypto()
        );

        $this->assertStringContainsString('Patient SSN: {ssn}cipher:audit-ssn:123-45-6789{/ssn} on file', $written);
        $this->assertStringNotContainsString(
            '123-45-6789',
            str_replace('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', '', $written)
        );
    }

    public function testCommentMarkersInsideQuotedLiteralsDoNotBypassRedaction(): void
    {
        $select = AuditBindRedactor::comment(
            "SELECT id FROM patient_data WHERE street = '123 Main St #4' AND ss = ?",
            ['123-45-6789'],
            $this->crypto()
        );
        $this->assertStringNotContainsString('123-45-6789', $select);
        $this->assertStringContainsString("'[redacted]'", $select);

        $update = AuditBindRedactor::comment(
            "UPDATE patient_data SET notes = 'foo -- bar', ss = ? WHERE pid = ?",
            ['123-45-6789', 42],
            $this->crypto()
        );
        $this->assertStringNotContainsString(
            '123-45-6789',
            str_replace('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', '', $update)
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $update);
    }

    public function testSingleSeparatorEmbeddedSsnIsRedactedAndEncrypted(): void
    {
        $like = AuditBindRedactor::comment(
            "SELECT pid FROM patient_data WHERE ss LIKE '%123-456789%'",
            [],
            $this->crypto()
        );
        $this->assertStringNotContainsString('123-456789', $like);
        $this->assertStringContainsString("'%[redacted]%'", $like);

        $bind = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE pid = ?',
            ['SSN 12345-6789', 42],
            $this->crypto()
        );
        $this->assertStringNotContainsString(
            '12345-6789',
            str_replace('{ssn}cipher:audit-ssn:12345-6789{/ssn}', '', $bind)
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:12345-6789{/ssn}', $bind);
    }

    public function testDoubleQuotedLiteralsBacktickIdentifiersAndNonCommentDoubleDashDoNotBypassRedaction(): void
    {
        $cases = [
            'SELECT id FROM patient_data WHERE street = "123 Main St #4" AND ss = ?',
            'SELECT id FROM patient_data WHERE notes = "a -- b" AND ss = ?',
            'SELECT id FROM patient_data WHERE notes = "/*" AND ss = ? AND x = "*/"',
            'SELECT id FROM patient_data WHERE a = 1--2 AND ss = ?',
            'SELECT `a#b`, ss FROM patient_data WHERE ss = ?',
            'SELECT id FROM patient_data WHERE notes = "say \\"#4\\" or ""--""" AND ss = ?',
            'SELECT `col``#1`, ss FROM patient_data WHERE `ss` = ?',
            "SELECT id FROM patient_data --\nWHERE ss = ?",
        ];

        foreach ($cases as $sql) {
            $comment = AuditBindRedactor::comment($sql, ['123-45-6789'], $this->crypto());
            $this->assertStringNotContainsString('123-45-6789', $comment, $sql);
            $this->assertStringContainsString("'[redacted]'", $comment, $sql);
        }

        $unquoted = AuditBindRedactor::comment(
            'SELECT id FROM patient_data WHERE street = "Apt #4" AND ss = 123456789',
            [],
            $this->crypto()
        );
        $this->assertStringNotContainsString('123456789', $unquoted);
        $this->assertStringContainsString("'[redacted]'", $unquoted);

        $like = AuditBindRedactor::comment(
            'SELECT id FROM patient_data WHERE street = "Apt #4" AND ss LIKE \'%123-45-6789%\'',
            [],
            $this->crypto()
        );
        $this->assertStringNotContainsString('123-45-6789', $like);
        $this->assertStringContainsString("'%[redacted]%'", $like);
    }

    public function testBacktickQuotedSensitiveColumnStillRedactsAndEncrypts(): void
    {
        $select = AuditBindRedactor::comment(
            'SELECT id FROM patient_data WHERE `ss` = ?',
            ['123-45-6789'],
            $this->crypto()
        );
        $this->assertStringNotContainsString('123-45-6789', $select);
        $this->assertStringContainsString("'[redacted]'", $select);

        $update = AuditBindRedactor::comment(
            'UPDATE patient_data SET `ss` = ? WHERE pid = ?',
            ['123-45-6789', 42],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $update);
        $this->assertStringNotContainsString(
            '123-45-6789',
            str_replace('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', '', $update)
        );
    }

    public function testDoubleQuotedLiteralsAndCommentApostrophesRedactCleanly(): void
    {
        $crypto = $this->crypto();
        $fromComment = AuditBindRedactor::comment(
            "/* patient's chart */ SELECT pid FROM patient_data WHERE ss = 'SSN_123-45-6789'",
            [],
            $crypto
        );
        $this->assertStringNotContainsString('123-45-6789', $fromComment);
        $this->assertStringContainsString("'SSN_[redacted]'", $fromComment);

        $fromDoubleQuoteApostrophe = AuditBindRedactor::comment(
            'SELECT pid FROM patient_data WHERE lname = "O\'Brien" AND ss = \'SSN_123-45-6789\'',
            [],
            $crypto
        );
        $this->assertStringNotContainsString('123-45-6789', $fromDoubleQuoteApostrophe);
        $this->assertStringContainsString("'SSN_[redacted]'", $fromDoubleQuoteApostrophe);

        $doubleQuotedWrite = AuditBindRedactor::comment(
            'UPDATE patient_data SET note = "SSN_123-45-6789", ss = "987-65-4321" WHERE pid = 4',
            [],
            $crypto
        );
        $this->assertStringContainsString('note = "SSN_{ssn}cipher:audit-ssn:123-45-6789{/ssn}"', $doubleQuotedWrite);
        $this->assertStringContainsString('ss = "{ssn}cipher:audit-ssn:987-65-4321{/ssn}"', $doubleQuotedWrite);

        $doubleQuotedLike = AuditBindRedactor::comment(
            'SELECT pid FROM patient_data WHERE ss LIKE "_123-45-6789"',
            [],
            $crypto
        );
        $this->assertStringContainsString('ss LIKE "_[redacted]"', $doubleQuotedLike);
    }

    public function testReadQueryOnSensitiveColumnRedactsNonSsnShapedPrefixBinds(): void
    {
        $comment = AuditBindRedactor::comment(
            'SELECT pid FROM patient_data WHERE ss LIKE ?',
            ['123-45%'],
            $this->crypto()
        );
        $this->assertStringNotContainsString('123-45', $comment);
        $this->assertStringContainsString("'[redacted]'", $comment);
    }

    public function testLargeQuotedLiteralDoesNotExhaustPcreJitStack(): void
    {
        $huge = str_repeat('a', 12000);
        $comment = AuditBindRedactor::comment(
            "UPDATE patient_data SET note = '{$huge}', ss = ? WHERE pid = 4",
            ['123-45-6789'],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $comment);
        $this->assertStringNotContainsString("'123-45-6789'", $comment);
    }

    public function testWithCteContainingReplaceFunctionIsStillClassifiedAsReadAndExecutableCommentsKeepBody(): void
    {
        $crypto = $this->crypto();
        $cteRead = AuditBindRedactor::comment(
            "WITH cleaned AS (SELECT REPLACE(fname, 'a', 'b') AS n, ss FROM patient_data) SELECT * FROM cleaned WHERE ss = ?",
            ['123-45-6789'],
            $crypto
        );
        $this->assertStringContainsString("'[redacted]'", $cteRead);
        $this->assertStringNotContainsString('{ssn}', $cteRead);
        $this->assertStringNotContainsString('123-45-6789', $cteRead);

        $execComment = AuditBindRedactor::comment(
            'SELECT /*! ss */ pid FROM patient_data WHERE id = ?',
            ['123-45-6789'],
            $crypto
        );
        $this->assertStringContainsString("'[redacted]'", $execComment);
        $this->assertStringNotContainsString('123-45-6789', $execComment);
    }

    public function testWhitespaceInsideEmbeddedMarkersAndInnermostReveal(): void
    {
        $crypto = $this->crypto();
        $written = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE pid = 4',
            ['Note: {ssn} 123-45-6789 {/ssn}'],
            $crypto
        );
        $this->assertSame("UPDATE patient_data SET ss = ? WHERE pid = 4 ('Note: {ssn}cipher:audit-ssn:123-45-6789{/ssn}')", $written);
        $this->assertSame(
            "UPDATE patient_data SET ss = ? WHERE pid = 4 ('Note: 123-45-6789')",
            AuditBindRedactor::reveal($written, $crypto, true)
        );

        $withStrayOpen = "note='{ssn} unrelated' ss='{ssn}cipher:audit-ssn:123-45-6789{/ssn}'";
        $this->assertSame(
            "note='{ssn} unrelated' ss='123-45-6789'",
            AuditBindRedactor::reveal($withStrayOpen, $crypto, true)
        );
    }

    public function testRevealHandlesLargeMarkedPayloadWithoutPcreStackExhaustion(): void
    {
        $huge = '{ssn}' . str_repeat('a', 30000) . '{/ssn}';
        $this->assertSame('[redacted]', AuditBindRedactor::reveal($huge, $this->crypto(), false));
        $this->assertSame('[redacted]', AuditBindRedactor::reveal($huge, $this->crypto(), true));
    }

    public function testScrubHandlesRepeatedMarkerPrefixWithoutPcreStackExhaustion(): void
    {
        $prefix = str_repeat('{ssn}', 9000);
        $comment = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ?, notes = ?',
            ['123-45-6789', $prefix . '123-45-6789{/ssn}'],
            $this->crypto(),
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $comment);
        $this->assertStringNotContainsString('123-45-6789', str_replace('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', '', $comment));
    }

    public function testPartialSsnReadLiteralWriteWhereAndSlashSeparatorAreHidden(): void
    {
        $crypto = $this->crypto();

        $readPartial = AuditBindRedactor::comment(
            "SELECT pid FROM patient_data WHERE ss LIKE '123-45%'",
            [],
            $crypto,
        );
        $this->assertStringNotContainsString('123-45%', $readPartial);
        $this->assertStringContainsString("'[redacted]'", $readPartial);

        $deletePartial = AuditBindRedactor::comment(
            'DELETE FROM patient_data WHERE ss LIKE ?',
            ['123-45%'],
            $crypto,
        );
        $this->assertStringNotContainsString('123-45%', str_replace('{ssn}cipher:audit-ssn:123-45%{/ssn}', '', $deletePartial));
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123-45%{/ssn}', $deletePartial);

        $slashWrite = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ?, postal_code = ? WHERE pid = ?',
            ['123/45/6789', '12345-6789', 7],
            $crypto,
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123/45/6789{/ssn}', $slashWrite);
        $this->assertStringContainsString("'12345-6789'", $slashWrite);
    }

    public function testRevealBlocksCrossContextDecryptionOracleForNonSsnSecrets(): void
    {
        $crypto = $this->crypto();
        $this->assertSame(
            '123-45-6789',
            AuditBindRedactor::reveal('{ssn}cipher:audit-ssn:123-45-6789{/ssn}', $crypto, true),
        );
        $this->assertSame(
            '[redacted]',
            AuditBindRedactor::reveal('{ssn}cipher:oauth2-client-secret-xyz{/ssn}', $crypto, true),
        );
        $this->assertSame(
            '[redacted]',
            AuditBindRedactor::reveal('{ssn}123-45-6789{/ssn}', $crypto, true),
        );
    }
    public function testDisabledEncryptionRedactsSensitiveWrites(): void
    {
        $crypto = $this->createMock(CryptoInterface::class);
        $crypto->method('encryptForDatabase')->willReturnCallback(
            static fn (?string $value): string => (string) $value
        );
        $written = AuditBindRedactor::comment(
            "UPDATE patient_data SET ss = ?, note = 'ok' WHERE pid = 1",
            ['123-45-6789'],
            $crypto
        );
        $this->assertSame(
            "UPDATE patient_data SET ss = ?, note = 'ok' WHERE pid = 1 ('[redacted]')",
            $written
        );
        $literal = AuditBindRedactor::comment(
            "UPDATE patient_data SET ss = '123-45%' WHERE pid = 1",
            [],
            $crypto
        );
        $this->assertSame("UPDATE patient_data SET ss = '[redacted]' WHERE pid = 1", $literal);
    }

    public function testExpressionsAndInsertSelectsProtectSensitiveValues(): void
    {
        $crypto = $this->crypto();
        $cases = [
            [
                "SELECT pid FROM patient_data WHERE ss BETWEEN TRIM('123-45%') AND CONCAT('123-', '46%')",
                [],
                "SELECT pid FROM patient_data WHERE ss BETWEEN TRIM('[redacted]') AND CONCAT('[redacted]', '[redacted]')",
            ],
            [
                "SELECT pid FROM patient_data WHERE ss >= '123-45' AND ss IN (TRIM('123-46%'))",
                [],
                "SELECT pid FROM patient_data WHERE ss >= '[redacted]' AND ss IN (TRIM('[redacted]'))",
            ],
            [
                "UPDATE patient_data SET ss = TRIM(?), ratio = 0.123456789, col123456789 = 1",
                ['abc'],
                "UPDATE patient_data SET ss = TRIM(?), ratio = 0.123456789, col123456789 = 1 ('{ssn}cipher:audit-ssn:abc{/ssn}')",
            ],
            [
                "INSERT INTO patient_data (fname, ss) SELECT fname, ss FROM (SELECT 'a' UNION SELECT 'b') sub UNION ALL SELECT 'Bob', '987-65%'",
                [],
                "INSERT INTO patient_data (fname, ss) SELECT fname, ss FROM (SELECT 'a' UNION SELECT 'b') sub UNION ALL SELECT 'Bob', '{ssn}cipher:audit-ssn:987-65%{/ssn}'",
            ],
            [
                "INSERT INTO patient_data (fname, ss) SELECT 'Alice', '123-45%' UNION (SELECT 'Bob', '987-65%')",
                [],
                "INSERT INTO patient_data (fname, ss) SELECT 'Alice', '{ssn}cipher:audit-ssn:123-45%{/ssn}' UNION (SELECT 'Bob', '{ssn}cipher:audit-ssn:987-65%{/ssn}')",
            ],
            [
                "INSERT INTO patient_data (score, fname, ss) SELECT 2 * 3, 'Alice', ? FROM src",
                ['abc'],
                "INSERT INTO patient_data (score, fname, ss) SELECT 2 * 3, 'Alice', ? FROM src ('{ssn}cipher:audit-ssn:abc{/ssn}')",
            ],
            [
                "INSERT INTO patient_data (a, b, ss) SELECT src.*, ? FROM src",
                ['abc'],
                "INSERT INTO patient_data (a, b, ss) SELECT src.*, ? FROM src ('{ssn}cipher:audit-ssn:abc{/ssn}')",
            ],
            [
                "UPDATE patient_data SET note = REPLACE(ss, '-', '') WHERE pid = (SELECT ? FROM other)",
                [42],
                "UPDATE patient_data SET note = REPLACE(ss, '-', '') WHERE pid = (SELECT ? FROM other) ('42')",
            ],
            [
                "INSERT INTO patient_data (fname, ss) SELECT 'Alice', ? ON DUPLICATE KEY UPDATE fname = 'Bob'",
                ['abc'],
                "INSERT INTO patient_data (fname, ss) SELECT 'Alice', ? ON DUPLICATE KEY UPDATE fname = 'Bob' ('{ssn}cipher:audit-ssn:abc{/ssn}')",
            ],
            [
                "INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM src ON DUPLICATE KEY UPDATE fname = ?",
                ['abc', 'Bob'],
                "INSERT INTO patient_data (fname, ss) SELECT fname, ? FROM src ON DUPLICATE KEY UPDATE fname = ? ('{ssn}cipher:audit-ssn:abc{/ssn}','Bob')",
            ],
            [
                "INSERT INTO patient_data (ss, fname) SELECT '123-45%', 'Alice' UNION (SELECT '987-65%', 'Bob') UNION SELECT '555-66%', 'Carol'",
                [],
                "INSERT INTO patient_data (ss, fname) SELECT '{ssn}cipher:audit-ssn:123-45%{/ssn}', 'Alice' UNION (SELECT '{ssn}cipher:audit-ssn:987-65%{/ssn}', 'Bob') UNION SELECT '{ssn}cipher:audit-ssn:555-66%{/ssn}', 'Carol'",
            ],
            [
                "INSERT INTO patient_data (fname, ss) (SELECT 'Alice', '123-45%' FROM t1) UNION (SELECT 'Bob', '987-65%' FROM t2)",
                [],
                "INSERT INTO patient_data (fname, ss) (SELECT 'Alice', '{ssn}cipher:audit-ssn:123-45%{/ssn}' FROM t1) UNION (SELECT 'Bob', '{ssn}cipher:audit-ssn:987-65%{/ssn}' FROM t2)",
            ],
            [
                "INSERT INTO patient_data (fname, ss) SELECT 'Alice', '123-45%' UNION (SELECT 'Bob', '987-65%') ON DUPLICATE KEY UPDATE fname = 'Carol'",
                [],
                "INSERT INTO patient_data (fname, ss) SELECT 'Alice', '{ssn}cipher:audit-ssn:123-45%{/ssn}' UNION (SELECT 'Bob', '{ssn}cipher:audit-ssn:987-65%{/ssn}') ON DUPLICATE KEY UPDATE fname = 'Carol'",
            ],
        ];
        foreach ($cases as [$sql, $binds, $expected]) {
            $this->assertSame($expected, AuditBindRedactor::comment($sql, $binds, $crypto), $sql);
        }
    }

    public function testRevealShowsOnlyTaggedAuditValues(): void
    {
        $crypto = $this->crypto();
        $stored = AuditBindRedactor::comment("UPDATE patient_data SET ss = ? WHERE pid = 1", ['123-45-678'], $crypto);
        $this->assertSame(
            "UPDATE patient_data SET ss = ? WHERE pid = 1 ('123-45-678')",
            AuditBindRedactor::reveal($stored, $crypto, true)
        );
        $this->assertSame(
            "UPDATE patient_data SET ss = ? WHERE pid = 1 ('[redacted]')",
            AuditBindRedactor::reveal($stored, $crypto, false)
        );
        $this->assertSame('[redacted]', AuditBindRedactor::reveal('{ssn}cipher:123456789{/ssn}', $crypto, true));
    }

    public function testCharsetIntroducerDoesNotLeaveASensitiveLiteral(): void
    {
        $sql = "UPDATE patient_data SET ss = _utf8'12345-6789' WHERE pid = 4";
        $this->assertSame("UPDATE patient_data SET ss = _utf8'[redacted]' WHERE pid = 4", AuditBindRedactor::comment($sql, []));
    }

    public function testNumericLiteralInASensitiveSlotIsProtected(): void
    {
        $sql = "UPDATE patient_data SET ss = 123456789.0 WHERE pid = 4";
        $this->assertSame("UPDATE patient_data SET ss = '[redacted]' WHERE pid = 4", AuditBindRedactor::comment($sql, []));
        $other = "UPDATE patient_data SET ss = '', ratio = 0.123456789 WHERE pid = 4";
        $this->assertSame($other, AuditBindRedactor::comment($other, []));
    }

    public function testNineDigitWriteIsEncryptedOnce(): void
    {
        $crypto = $this->crypto();
        $sql = "UPDATE patient_data SET ss = 123456789 WHERE id = 4";
        $written = AuditBindRedactor::comment($sql, [], $crypto);
        $this->assertSame("UPDATE patient_data SET ss = '{ssn}cipher:audit-ssn:123456789{/ssn}' WHERE id = 4", $written);
        $this->assertSame("UPDATE patient_data SET ss = '123456789' WHERE id = 4", AuditBindRedactor::reveal($written, $crypto, true));
    }

    public function testARepeatedNumericSpanIsRedactedOnce(): void
    {
        $sql = "SELECT pid FROM patient_data WHERE ss IN (ss = 123456789.0)";
        $this->assertSame("SELECT pid FROM patient_data WHERE ss IN (ss = '[redacted]')", AuditBindRedactor::comment($sql, []));
    }

    public function testBinaryIntroducersProtectBindsAndLiterals(): void
    {
        $bind = "UPDATE patient_data SET ss = BINARY ? WHERE pid = 4";
        $this->assertSame($bind . " ('[redacted]')", AuditBindRedactor::comment($bind, ['12345-6789']));
        $literal = "UPDATE patient_data SET ss = BINARY N'12345-6789' WHERE pid = 4";
        $this->assertSame("UPDATE patient_data SET ss = BINARY N'[redacted]' WHERE pid = 4", AuditBindRedactor::comment($literal, []));
    }

    public function testHexLiteralInASensitiveSlotIsProtected(): void
    {
        $sql = "UPDATE patient_data SET ss = 0x313233343536373839 WHERE pid = 4";
        $this->assertSame("UPDATE patient_data SET ss = '[redacted]' WHERE pid = 4", AuditBindRedactor::comment($sql, []));
        $quoted = "UPDATE patient_data SET ss = X'313233343536373839' WHERE pid = 4";
        $this->assertSame("UPDATE patient_data SET ss = X'[redacted]' WHERE pid = 4", AuditBindRedactor::comment($quoted, []));
    }

    public function testCaseResultOnASensitiveColumnIsProtected(): void
    {
        $sql = "UPDATE patient_data SET ss = CASE WHEN pid = 4 THEN '123/45/6789' ELSE '' END";
        $this->assertSame(
            "UPDATE patient_data SET ss = CASE WHEN pid = 4 THEN '[redacted]' ELSE '' END",
            AuditBindRedactor::comment($sql, [])
        );
    }

    public function testNamedPlaceholderOnASensitiveColumnIsProtected(): void
    {
        $sql = "UPDATE patient_data SET ss = :ss WHERE pid = :pid";
        $this->assertSame(
            $sql . " ('[redacted]','4')",
            AuditBindRedactor::comment($sql, ['ss' => '123/45/6789', 'pid' => 4])
        );
        $other = "UPDATE patient_data SET fname = :fname WHERE pid = :pid";
        $this->assertSame(
            $other . " ('123/45/6789','4')",
            AuditBindRedactor::comment($other, ['fname' => '123/45/6789', 'pid' => 4])
        );
    }

    public function testNestedMarkersStillExposeTheInnerNumber(): void
    {
        $value = str_repeat('{ssn}', 4) . '123-45-6789' . str_repeat('{/ssn}', 4);
        $written = AuditBindRedactor::comment('UPDATE patient_data SET ss = ?', [$value]);
        $this->assertSame("UPDATE patient_data SET ss = ? ('[redacted]')", $written);
    }

    public function testNestedCaseInAConditionKeepsConditionValuesReadable(): void
    {
        $sql = "UPDATE patient_data SET ss = CASE WHEN sex = CASE WHEN pid = 4 THEN ? ELSE ? END THEN ? ELSE ss END WHERE pid = ?";
        $this->assertSame(
            $sql . " ('Male','Female','[redacted]','4')",
            AuditBindRedactor::comment($sql, ['Male', 'Female', '123/45/6789', 4])
        );
        $result = "UPDATE patient_data SET ss = CASE WHEN pid = ? THEN CASE WHEN sex = ? THEN ? ELSE ? END ELSE ? END";
        $this->assertSame(
            $result . " ('4','Male','[redacted]','[redacted]','[redacted]')",
            AuditBindRedactor::comment($result, [4, 'Male', '123/45/6789', '987/65/4321', '111/22/3333'])
        );
    }

    public function testCaseDistinctNamedPlaceholdersRedactEveryBind(): void
    {
        $sql = "UPDATE patient_data SET ss = :value, fname = :VALUE";
        $this->assertSame($sql . " ('[redacted]','[redacted]')", AuditBindRedactor::comment($sql, ['value' => '123/45/6789', 'VALUE' => 'Ada']));
        $this->assertSame($sql . " ('[redacted]','[redacted]')", AuditBindRedactor::comment($sql, ['123/45/6789', 'Ada']));
        $reversed = "UPDATE patient_data SET fname = :VALUE, ss = :value";
        $this->assertSame($reversed . " ('[redacted]','[redacted]')", AuditBindRedactor::comment($reversed, ['Ada', '123/45/6789']));
        $same = "UPDATE patient_data SET ss = :value, fname = :fname";
        $this->assertSame($same . " ('[redacted]','Ada')", AuditBindRedactor::comment($same, ['value' => '123/45/6789', 'fname' => 'Ada']));
    }

    public function testAValueBeforeTheColumnIsProtected(): void
    {
        $crypto = $this->crypto();
        $qmark = AuditBindRedactor::comment("UPDATE patient_data SET fname = ? WHERE ? = ss", ['Ada', '123/45/6789'], $crypto);
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123/45/6789{/ssn}', $qmark);
        $this->assertStringContainsString("'Ada'", $qmark);
        $this->assertStringNotContainsString('123/45/6789', str_replace('{ssn}cipher:audit-ssn:123/45/6789{/ssn}', '', $qmark));

        $named = AuditBindRedactor::comment("UPDATE patient_data SET fname = :fname WHERE :ssn = ss", ['fname' => 'Ada', 'ssn' => '123/45/6789'], $crypto);
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123/45/6789{/ssn}', $named);
        $this->assertStringContainsString("'Ada'", $named);

        $qualified = "UPDATE patient_data SET fname = ? WHERE ? = p.subscriber_ss";
        $this->assertSame($qualified . " ('Ada','[redacted]')", AuditBindRedactor::comment($qualified, ['Ada', '123/45/6789']));
        $notLike = "UPDATE patient_data SET fname = ? WHERE ? NOT LIKE ssn";
        $this->assertSame($notLike . " ('Ada','[redacted]')", AuditBindRedactor::comment($notLike, ['Ada', '123/45/6789']));
        $literal = "UPDATE patient_data SET fname = 'Ada' WHERE '123/45/6789' = ss";
        $this->assertSame("UPDATE patient_data SET fname = 'Ada' WHERE '[redacted]' = ss", AuditBindRedactor::comment($literal, []));

        // A bind compared with another column stays as it is.
        $other = "UPDATE patient_data SET lname = ? WHERE ? = fname AND ss IS NOT NULL";
        $this->assertSame($other . " ('Lovelace','Ada')", AuditBindRedactor::comment($other, ['Lovelace', 'Ada']));
    }

    public function testANamedBinaryOperandIsProtected(): void
    {
        $written = AuditBindRedactor::comment(
            "UPDATE patient_data SET ss = BINARY :ssn WHERE pid = :pid",
            ['ssn' => '123/45/6789', 'pid' => 4],
            $this->crypto()
        );
        $this->assertStringContainsString('{ssn}cipher:audit-ssn:123/45/6789{/ssn}', $written);
        $this->assertStringContainsString("'4'", $written);
        $this->assertStringNotContainsString('123/45/6789', str_replace('{ssn}cipher:audit-ssn:123/45/6789{/ssn}', '', $written));
    }
}
