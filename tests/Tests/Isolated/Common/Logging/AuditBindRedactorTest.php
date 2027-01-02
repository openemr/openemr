<?php

/**
 * Tests for AuditBindRedactor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use Doctrine\DBAL\Connection;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Logging\AuditBindRedactor;
use OpenEMR\Common\Logging\AuditCrypto;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\PatientReview\ReviewRequestMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AuditBindRedactorTest extends TestCase
{
    public function testWriteEncryptsNineDigitRunsAndReadRedactsEveryValue(): void
    {
        $crypto = $this->fakeCrypto();

        $write = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ?, fname = ? WHERE pid = ?',
            ['123-45-6789', 'Ann', 42],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $write);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}', $write);
        self::assertStringContainsString("'Ann'", $write);
        self::assertSame(
            "UPDATE patient_data SET ss = ?, fname = ? WHERE pid = ? ('123-45-6789','Ann','42')",
            AuditBindRedactor::reveal($write, $crypto, true),
        );
        self::assertSame(
            "UPDATE patient_data SET ss = ?, fname = ? WHERE pid = ? ('[redacted]','Ann','42')",
            AuditBindRedactor::reveal($write, $crypto, false),
        );

        $read = AuditBindRedactor::comment(
            "SELECT pid FROM patient_data WHERE ss = ? AND lname = 'Smith'",
            ['123-45-6789'],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $read);
        self::assertSame("SELECT pid FROM patient_data WHERE ss = ? AND lname = '[redacted]' ('[redacted]')", $read);
    }

    public function testKojiromikeSixEdgeCasesAreAllProtected(): void
    {
        $crypto = $this->fakeCrypto();

        // 1. RIGHT(ss, 4) = '6789' on read
        $c1 = AuditBindRedactor::comment("SELECT pid FROM patient_data WHERE RIGHT(ss, 4) = '6789'", [], $crypto);
        self::assertStringNotContainsString('6789', $c1);
        self::assertStringContainsString("'[redacted]'", $c1);

        // 2. TRIM(ss) = ? with slashes
        $c2 = AuditBindRedactor::comment('UPDATE patient_data SET ss = TRIM(?) WHERE pid = 1', ['123/45/6789'], $crypto);
        self::assertStringNotContainsString('123/45/6789', $c2);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332f34352f36373839{/ssn}', $c2);

        // 3. Adjacent MySQL string literals '123' '45' '6789'
        $c3 = AuditBindRedactor::comment("UPDATE patient_data SET ss = '123' '45' '6789' WHERE pid = 1", [], $crypto);
        self::assertStringNotContainsString('123', $c3);
        self::assertStringNotContainsString('6789', $c3);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a313233343536373839{/ssn}', $c3);

        // 4. INSERT ... SELECT with backticked from identifier
        $c4 = AuditBindRedactor::comment(
            "INSERT INTO patient_data (`from`, ss) SELECT 'x', '123-45-6789'",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $c4);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}', $c4);

        // 5 & 6. Portal JSON payloads on patient_review_request and patient_review_event
        $portalInsert = 'INSERT INTO `patient_review_request` (`uuid`, `pid`, `type`, `resource_type`, `source`,'
            . ' `client_id`, `status`, `summary`, `payload`, `payload_format`, `target_table`, `target_id`,'
            . ' `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $payload = Json::encode(['fname' => 'Ann', 'ss' => '123-45-6789']);
        $c5 = AuditBindRedactor::comment(
            $portalInsert,
            ['uuid', 1, 'profile', null, 'portal', null, 'pending', 'Profile update', $payload, 'json', 'patient_data', '1', '2026-12-30 23:00:00', '2026-12-30 23:00:00'],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $c5);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}', $c5);
        self::assertStringContainsString('"ss":"123-45-6789"', AuditBindRedactor::reveal($c5, $crypto, true));
        self::assertStringContainsString('"ss":"[redacted]"', AuditBindRedactor::reveal($c5, $crypto, false));

        $c6 = AuditBindRedactor::comment(
            'INSERT INTO patient_review_event (request_id, event_type, payload, created_at) VALUES (?, ?, ?, ?)',
            [5, 'updated', '{"subscriber_ss":"987 65 4321"}', '2026-12-30 23:00:00'],
            $crypto,
        );
        self::assertStringNotContainsString('987 65 4321', $c6);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3938372036352034333231{/ssn}', $c6);
    }

    public function testPortalReplacePayloadAndNonSensitiveQueries(): void
    {
        $crypto = $this->fakeCrypto();

        $replace = AuditBindRedactor::comment(
            'UPDATE patient_review_request SET payload = ?, updated_at = ? WHERE id = ?',
            ['{"ssn":"123.45.6789","fname":"Ann"}', '2026-12-30 23:00:00', 7],
            $crypto,
        );
        self::assertStringNotContainsString('123.45.6789', $replace);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332e34352e36373839{/ssn}', $replace);

        // Non-sensitive SQL and non-sensitive binds pass through unchanged
        $plain = AuditBindRedactor::comment(
            'UPDATE patient_data SET fname = ?, postal_code = ? WHERE pid = ?',
            ['Ann', '12345-6789', 7],
            $crypto,
        );
        self::assertSame(
            "UPDATE patient_data SET fname = ?, postal_code = ? WHERE pid = ? ('Ann','12345-6789','7')",
            $plain,
        );
    }

    public function testSubscriberSsSsnAndUnquotedNumbersAreProtected(): void
    {
        $crypto = $this->fakeCrypto();

        $ins = AuditBindRedactor::comment(
            'INSERT INTO `insurance_data` (`pid`, `subscriber_ss`) VALUES (?, ?)',
            [4, '123-45-6789'],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $ins);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}', $ins);

        $unquotedWrite = AuditBindRedactor::comment(
            'UPDATE patient_data SET ssn = 123456789 WHERE pid = 4',
            [],
            $crypto,
        );
        self::assertStringNotContainsString('123456789', $unquotedWrite);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a313233343536373839{/ssn}', $unquotedWrite);

        $unquotedRead = AuditBindRedactor::comment(
            'SELECT pid FROM patient_data WHERE ss = 123456789',
            [],
            $crypto,
        );
        self::assertSame('SELECT pid FROM patient_data WHERE ss = [redacted]', $unquotedRead);
    }

    public function testLeadingCommentsAndWithCteWriteVsRead(): void
    {
        $crypto = $this->fakeCrypto();

        $commentWrite = AuditBindRedactor::comment(
            "/* audit */ -- note\nUPDATE patient_data SET ss = ? WHERE pid = 1",
            ['123-45-6789'],
            $crypto,
        );
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}', $commentWrite);

        $cteWrite = AuditBindRedactor::comment(
            'WITH target AS (SELECT pid FROM patient_data WHERE pid = 1) UPDATE patient_data SET ss = ? WHERE pid IN (SELECT pid FROM target)',
            ['123-45-6789'],
            $crypto,
        );
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}', $cteWrite);

        $cteRead = AuditBindRedactor::comment(
            'WITH target AS (SELECT pid FROM patient_data WHERE ss = ?) SELECT pid FROM target',
            ['123-45-6789'],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $cteRead);
        self::assertStringContainsString("('[redacted]')", $cteRead);
    }

    public function testEncryptionFailureAndKeyFileErrorExceptionFallBackToRedacted(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $cryptoGenFail = $this->createMock(CryptoInterface::class);
        $cryptoGenFail->method('encryptForDatabase')->willThrowException(new CryptoGenException('bad key'));
        $c1 = AuditBindRedactor::comment('UPDATE patient_data SET ss = ? WHERE pid = 1', ['123-45-6789'], $cryptoGenFail, $logger);
        self::assertStringNotContainsString('123-45-6789', $c1);
        self::assertStringContainsString("('[redacted]')", $c1);

        // Under ErrorHandlingMode::Throw (CLI), AuditCrypto suppresses key-file warnings so CryptoGenException is caught
        $conn = $this->createMock(Connection::class);
        $auditCrypto = new AuditCrypto($conn);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $missingPath = sys_get_temp_dir() . '/openemr-nonexistent-dir-' . bin2hex(random_bytes(8)) . '/key';
            $readMethod = new \ReflectionMethod(AuditCrypto::class, 'fileGetContents');
            self::assertFalse($readMethod->invoke($auditCrypto, $missingPath));
            $writeMethod = new \ReflectionMethod(AuditCrypto::class, 'filePutContents');
            self::assertFalse($writeMethod->invoke($auditCrypto, $missingPath, 'x'));
        } finally {
            restore_error_handler();
        }

        // Null crypto (disabled encryption) redacts
        $c3 = AuditBindRedactor::comment('UPDATE patient_data SET ss = ? WHERE pid = 1', ['123-45-6789'], null);
        self::assertStringContainsString("('[redacted]')", $c3);
    }

    public function testRevealBlocksCrossContextOracleAndHandlesNestedMarkersAndLargePayloads(): void
    {
        $crypto = $this->fakeCrypto();

        // Cross-context secret without audit-ssn: prefix must stay redacted
        self::assertSame(
            '[redacted]',
            AuditBindRedactor::reveal('{ssn}enc:6170692d7365637265742d746f6b656e{/ssn}', $crypto, true),
        );

        // Fake markers around SSN in write input are absorbed
        $marked = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE pid = 1',
            ['{ssn}123-45-6789{/ssn}'],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $marked);
        self::assertStringContainsString("'{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}'", $marked);

        // Large payload without PCRE backtracking
        $big = str_repeat('a', 100000) . '{ssn}enc:61756469742d73736e3a3132332d34352d36373839{/ssn}' . str_repeat('b', 100000);
        self::assertStringContainsString('123-45-6789', AuditBindRedactor::reveal($big, $crypto, true));
        self::assertStringNotContainsString('123-45-6789', AuditBindRedactor::reveal($big, $crypto, false));
    }

    public function testTradeoffZipPlusFourInSensitiveWriteIsEncryptedAndRecoverable(): void
    {
        $crypto = $this->fakeCrypto();

        $write = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ?, postal_code = ? WHERE pid = ?',
            ['123-45-6789', '53703-1234', 1],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $write);
        self::assertStringContainsString('{ssn}enc:61756469742d73736e3a35333730332d31323334{/ssn}', $write);
        self::assertStringContainsString("'53703-1234'", AuditBindRedactor::reveal($write, $crypto, true));
    }

    public function testBinaryUuidBindsDoNotThrowOnSensitiveWritesOrReads(): void
    {
        $crypto = $this->fakeCrypto();
        $binaryUuid = "\x80\xff\x01\x93\xa8\xb2\xc3\xd4\x7e\x5f\x89\x01\x23\x45\x67\x89";

        $ins = AuditBindRedactor::comment(
            'INSERT INTO patient_data (uuid, fname, ss) VALUES (?, ?, ?)',
            [$binaryUuid, 'Ann', '123-45-6789'],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $ins);
        self::assertStringContainsString('123-45-6789', AuditBindRedactor::reveal($ins, $crypto, true));
        self::assertStringNotContainsString('123-45-6789', AuditBindRedactor::reveal($ins, $crypto, false));

        $upd = AuditBindRedactor::comment(
            'UPDATE insurance_data SET subscriber_ss = ? WHERE uuid = ?',
            ['987-65-4321', $binaryUuid],
            $crypto,
        );
        self::assertStringNotContainsString('987-65-4321', $upd);
        self::assertStringContainsString('987-65-4321', AuditBindRedactor::reveal($upd, $crypto, true));

        $binaryWithSsn = "\x80\xff123-45-6789\xfe";
        $mixed = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE pid = ?',
            [$binaryWithSsn, 7],
            $crypto,
        );
        self::assertStringNotContainsString('123-45-6789', $mixed);
        self::assertStringContainsString('123-45-6789', AuditBindRedactor::reveal($mixed, $crypto, true));

        $read = AuditBindRedactor::comment(
            "SELECT pid FROM patient_data WHERE uuid = \x80\xff AND ss = 123456789",
            [$binaryUuid],
            $crypto,
        );
        self::assertStringNotContainsString('123456789', $read);
        self::assertStringContainsString("'[redacted]'", $read);
    }

    public function testMultiSpaceSeparatorsHexLiteralsAndAdversarialInputs(): void
    {
        $crypto = $this->fakeCrypto();

        $multiSpace = AuditBindRedactor::comment(
            'UPDATE insurance_data SET subscriber_ss = ? WHERE id = ?',
            ['123  45  6789', 12],
            $crypto,
        );
        self::assertStringNotContainsString('123  45  6789', $multiSpace);
        self::assertSame(
            "UPDATE insurance_data SET subscriber_ss = ? WHERE id = ? ('123  45  6789','12')",
            AuditBindRedactor::reveal($multiSpace, $crypto, true),
        );
        self::assertStringNotContainsString('123  45  6789', AuditBindRedactor::reveal($multiSpace, $crypto, false));

        // Hex literal containing a 9-digit decimal substring (313233342) must be encrypted as one token.
        $hexSplit = AuditBindRedactor::comment(
            "UPDATE patient_data SET ss = X'313233342d3536373839', uuid = X'0193a8b2c3d47e5f890123456789abcd' WHERE pid = 5",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('313233342d3536373839', $hexSplit);
        self::assertStringNotContainsString('d3536373839', $hexSplit);
        self::assertStringContainsString("X'0193a8b2c3d47e5f890123456789abcd'", $hexSplit);
        self::assertSame(
            "UPDATE patient_data SET ss = X'313233342d3536373839', uuid = X'0193a8b2c3d47e5f890123456789abcd' WHERE pid = 5",
            AuditBindRedactor::reveal($hexSplit, $crypto, true),
        );
        self::assertStringNotContainsString('d3536373839', AuditBindRedactor::reveal($hexSplit, $crypto, false));

        // Literal fake {ssn} markers must not bypass hex SSN encryption.
        $fakeMarker = AuditBindRedactor::comment(
            "UPDATE patient_data SET fname = '{ssn}', ss = X'313233343536373839', postal_code = '53703-1234' WHERE pid = 5",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('313233343536373839', $fakeMarker);
        self::assertStringNotContainsString('313233343536373839', AuditBindRedactor::reveal($fakeMarker, $crypto, false));

        // Unquoted 0x hex literal on write and read.
        $hexUnquoted = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = 0x3132332d34352d36373839 WHERE pid = 5',
            [],
            $crypto,
        );
        self::assertStringNotContainsString('3132332d34352d36373839', $hexUnquoted);
        self::assertStringContainsString('0x3132332d34352d36373839', AuditBindRedactor::reveal($hexUnquoted, $crypto, true));

        $hexRead = AuditBindRedactor::comment(
            'SELECT pid FROM patient_data WHERE ss = 0x313233343536373839',
            [],
            $crypto,
        );
        self::assertStringNotContainsString('313233343536373839', $hexRead);
        self::assertStringContainsString('[redacted]', $hexRead);

        // Quoted hex literal immediately followed by a SQL keyword with no space (MySQL allows X'...'WHERE).
        $hexNoSpace = AuditBindRedactor::comment(
            "UPDATE patient_data SET ss = X'313233343536373839'WHERE pid = 5",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('313233343536373839', $hexNoSpace);
        self::assertSame(
            "UPDATE patient_data SET ss = X'313233343536373839'WHERE pid = 5",
            AuditBindRedactor::reveal($hexNoSpace, $crypto, true),
        );
        self::assertStringNotContainsString('313233343536373839', AuditBindRedactor::reveal($hexNoSpace, $crypto, false));

        $hexNoSpaceSplit = AuditBindRedactor::comment(
            "UPDATE patient_data SET ss = X'313233342d3536373839'WHERE pid = 5",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('313233342d3536373839', $hexNoSpaceSplit);
        self::assertStringNotContainsString('d3536373839', $hexNoSpaceSplit);
        self::assertStringNotContainsString('d3536373839', AuditBindRedactor::reveal($hexNoSpaceSplit, $crypto, false));

        // Repeated backslash/slash separators (4 literal backslashes per digit, 41 bytes) must not trigger PCRE catastrophic backtracking.
        $redos = str_repeat('1\\\\\\\\', 8) . 'x';
        $redosOut = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE pid = ?',
            [$redos, 5],
            $crypto,
        );
        self::assertStringContainsString('UPDATE patient_data SET ss = ?', $redosOut);
    }

    public function testHexLiteralsAreRecognizedOnlyOutsideQuotes(): void
    {
        $crypto = $this->fakeCrypto();

        // Inside quotes, 0x is ordinary text, so the digits after it are still encrypted.
        foreach (["'0x123456789'", "'0x123-45-6789'", '"0x123456789"', "\"X'123456789'\"", "'id 0xab123456789'"] as $literal) {
            $sql = "UPDATE patient_data SET ss = $literal WHERE pid = 5";
            $write = AuditBindRedactor::comment($sql, [], $crypto);
            self::assertStringContainsString('{ssn}enc:', $write);
            self::assertDoesNotMatchRegularExpression('/123-?45-?6789/', $write);
            self::assertDoesNotMatchRegularExpression('/123-?45-?6789/', AuditBindRedactor::reveal($write, $crypto, false));
            self::assertSame($sql, AuditBindRedactor::reveal($write, $crypto, true));
        }

        // A hex UUID keeps its digits, and a hex-looking alias keeps its name.
        $uuid = "UPDATE patient_data SET ss = '', uuid = 0x0193a8b2c3d47e5fa123456789abcdef WHERE pid = 5";
        self::assertSame($uuid, AuditBindRedactor::comment($uuid, [], $crypto));
        $alias = 'SELECT ss AS `0xface` FROM patient_data';
        self::assertSame($alias, AuditBindRedactor::comment($alias, [], $crypto));
    }

    public function testJsonEscapedSeparatorsAreProtected(): void
    {
        $crypto = $this->fakeCrypto();
        $mapper = new ReviewRequestMapper();
        $insert = 'INSERT INTO patient_review_request (payload) VALUES (?)';
        $update = 'UPDATE patient_data SET ss = ss, note = ? WHERE pid = 5';

        foreach (["\u{2010}", "\u{2011}", "\u{2013}", "\u{a0}", "\u{1f600}", "\t"] as $separator) {
            $number = implode($separator, ['123', '45', '6789']);
            foreach ([$number, $separator . '123-45-6789' . $separator] as $value) {
                $payload = $mapper->encodePayload(['ss' => $value, 'city' => 'Zürich']);
                foreach ([$insert, $update] as $sql) {
                    $write = AuditBindRedactor::comment($sql, [$payload], $crypto);
                    self::assertStringContainsString('{ssn}enc:', $write);
                    self::assertStringNotContainsString('6789', $write);
                    self::assertStringNotContainsString('6789', AuditBindRedactor::reveal($write, $crypto, false));
                    self::assertStringContainsString($value, AuditBindRedactor::reveal($write, $crypto, true));
                    self::assertStringNotContainsString('6789', AuditBindRedactor::comment($sql, [$payload]));
                }
            }
        }

        // Escaped quotes, backslashes, newlines, and lone surrogates stay as written.
        $payload = '{"ss":"","note":"a\\\\u2010b \\u0022c\\" \\u005c \\n \\u000a \\ud800"}';
        self::assertSame("$insert ('$payload')", AuditBindRedactor::comment($insert, [$payload], $crypto));
    }

    public function testNumberAfterOtherDigitsIsProtectedInFull(): void
    {
        $crypto = $this->fakeCrypto();
        $sql = 'UPDATE insurance_data SET subscriber_ss = ?, subscriber_street = ?';
        $number = '123-45-6789';

        foreach (['12 ', '1234 ', '12345 ', '1980-01-02 ', '01/02/1980 ', '1/2/1980 ', '987-65-4321 '] as $prefix) {
            $value = 'Note ' . $prefix . $number;
            $write = AuditBindRedactor::comment($sql, [$number, $value], $crypto);
            self::assertDoesNotMatchRegularExpression('/45-|6789/', AuditBindRedactor::reveal($write, $crypto, false));
            self::assertSame("$sql ('$number','$value')", AuditBindRedactor::reveal($write, $crypto, true));
        }

        // A ten-digit phone number is still not a nine-digit run.
        $phone = '555-123-4567';
        self::assertSame("$sql ('','$phone')", AuditBindRedactor::comment($sql, ['', $phone], $crypto));

        // A long chain of overlapping runs does not hit a PCRE limit.
        $chain = str_repeat($number . ' ', 20000) . $number;
        $write = AuditBindRedactor::comment($sql, ['', $chain], $crypto);
        self::assertSame("$sql ('','[redacted]')", AuditBindRedactor::reveal($write, $crypto, false));
        self::assertSame("$sql ('','$chain')", AuditBindRedactor::reveal($write, $crypto, true));
    }

    private function fakeCrypto(): CryptoInterface
    {
        $crypto = $this->createMock(CryptoInterface::class);
        $crypto->method('encryptForDatabase')->willReturnCallback(static fn (string $plain): string => 'enc:' . bin2hex($plain));
        $crypto->method('decryptFromDatabase')->willReturnCallback(static function (string $cipher): string {
            if (!str_starts_with($cipher, 'enc:')) {
                return '';
            }
            $decoded = hex2bin(substr($cipher, 4));
            return $decoded === false ? '' : $decoded;
        });

        return $crypto;
    }

    public function testJsonEscapedSlashUtf8SeparatorAndCommentApostrophes(): void
    {
        $crypto = $this->fakeCrypto();
        $jsonSlash = Json::encode(['ss' => '123/45/6789']);
        $outJson = AuditBindRedactor::comment(
            'INSERT INTO patient_review_request (payload) VALUES (?)',
            [$jsonSlash],
            $crypto,
        );
        self::assertStringNotContainsString('123', $outJson);
        self::assertStringNotContainsString('6789', $outJson);
        self::assertStringContainsString('{ssn}enc:', $outJson);

        $outUtf8 = AuditBindRedactor::comment(
            'UPDATE patient_data SET ss = ? WHERE pid = 1',
            ["123\u{2013}45\u{2013}6789"],
            $crypto,
        );
        self::assertStringNotContainsString('6789', $outUtf8);
        self::assertStringContainsString('{ssn}enc:', $outUtf8);

        $outCommentRead = AuditBindRedactor::comment(
            "/* patient's chart */ SELECT pid FROM patient_data WHERE RIGHT(ss, 4) = '6789'",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('6789', $outCommentRead);
        self::assertStringContainsString("'[redacted]'", $outCommentRead);

        $outCommentWrite = AuditBindRedactor::comment(
            "/* patient's chart */ UPDATE patient_data SET ss = '123' '45' '6789' WHERE pid = 1",
            [],
            $crypto,
        );
        self::assertStringNotContainsString('6789', $outCommentWrite);
        self::assertStringContainsString('{ssn}enc:', $outCommentWrite);
    }
}
