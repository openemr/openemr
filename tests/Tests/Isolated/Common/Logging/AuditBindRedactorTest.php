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
        $payload = json_encode(['fname' => 'Ann', 'ss' => '123-45-6789'], JSON_THROW_ON_ERROR);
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
        $jsonSlash = json_encode(['ss' => '123/45/6789'], JSON_THROW_ON_ERROR);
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
