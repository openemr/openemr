<?php

/**
 * Tests for AtnaSink
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use Composer\Pcre\Preg;
use DateTimeImmutable;
use OpenEMR\Common\Logging\Audit\Atna\WriterInterface;
use OpenEMR\Common\Logging\Audit\AtnaSink;
use OpenEMR\Common\Logging\Audit\Event;
use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class AtnaSinkTest extends TestCase
{
    private ClockInterface&MockObject $clock;

    protected function setUp(): void
    {
        $this->clock = $this->createMock(ClockInterface::class);
        $this->clock->method('now')
            ->willReturn(new DateTimeImmutable('2026-03-10T12:00:00+00:00'));
    }

    private function createEvent(
        string $event,
        string $user = 'testuser',
        string $group = 'testgroup',
        int $patientId = 0,
        int $success = 1,
        string $comments = 'Test comment',
    ): Event {
        return new Event(
            current_datetime: '2026-03-10 12:00:00',
            event: $event,
            category: 'test',
            user: $user,
            group: $group,
            comments: $comments,
            user_notes: '',
            patientId: $patientId,
            success: $success,
            logFrom: 'open-emr',
            menuItemId: null,
            ccdaDocId: null,
            api: null,
        );
    }

    public function testRecordDoesNothingWhenHostIsEmpty(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->never())->method('writeMessage');

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: '',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login'));
    }

    public function testRecordCallsWriterWhenEnabled(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message): bool {
                self::assertStringContainsString('AuditMessage', $message);
                self::assertStringContainsString('IHE+RFC-3881', $message);
                self::assertStringContainsString('code="110114"', $message);
                self::assertStringContainsString('displayName="User Authentication"', $message);
                self::assertStringContainsString('code="110122"', $message);
                self::assertStringContainsString('displayName="Login"', $message);
                self::assertStringNotContainsString('eventIDcode', $message);
                self::assertStringContainsString("\xEF\xBB\xBF", $message);
                self::assertStringContainsString('ParticipantObjectDetail', $message);
                self::assertStringContainsString('testuser', $message);
                self::assertStringContainsString('Login', $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login'));
    }

    #[DataProvider('eventActionCodeProvider')]
    public function testEventActionCodesAreCorrect(string $event, string $expectedCode): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message) use ($expectedCode): bool {
                self::assertStringContainsString("EventActionCode=\"{$expectedCode}\"", $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent($event));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function eventActionCodeProvider(): array
    {
        return [
            'create' => ['patient-record-create', 'C'],
            'insert' => ['patient-record-insert', 'C'],
            'select' => ['patient-record-select', 'R'],
            'update' => ['patient-record-update', 'U'],
            'delete' => ['patient-record-delete', 'D'],
            'execute (default)' => ['login', 'E'],
        ];
    }

    #[DataProvider('eventDisplayNameProvider')]
    public function testEventDisplayNamesAreCorrect(string $event, string $expectedDisplayName): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message) use ($expectedDisplayName): bool {
                self::assertStringContainsString("displayName=\"{$expectedDisplayName}\"", $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent($event));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function eventDisplayNameProvider(): array
    {
        return [
            'patient-record' => ['patient-record-select', 'Patient Record'],
            'view' => ['view-encounter', 'Patient Record'],
            'login' => ['login', 'Login'],
            'logout' => ['logout', 'Logout'],
            'scheduling' => ['scheduling-update', 'Patient Care Assignment'],
            'security-administration' => ['security-administration-insert', 'Security Administration'],
            'other (passthrough)' => ['custom-event', 'custom-event'],
        ];
    }

    public function testSuccessOutcomeIs0(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message): bool {
                self::assertStringContainsString('EventOutcomeIndicator="0"', $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login'));
    }

    public function testFailureOutcomeIs4(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message): bool {
                self::assertStringContainsString('EventOutcomeIndicator="4"', $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login', success: 0));
    }

    public function testPatientIdIncludedForPatientRecordEvents(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message): bool {
                self::assertStringContainsString('ParticipantObjectID="12345"', $message);
                self::assertStringContainsString('Patient Number', $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('patient-record-select', patientId: 12345));
    }

    public function testPatientIdNotIncludedWhenZero(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message): bool {
                self::assertStringNotContainsString('Patient Number', $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('patient-record-select'));
    }

    public function testXmlDropsCharactersXmlForbids(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->with(self::callback(function (string $message): bool {
                self::assertStringNotContainsString("\xEF\xBF\xBE", $message);
                self::assertStringNotContainsString("\xEF\xBF\xBF", $message);
                self::assertStringContainsString('ab', $message);
                self::assertStringContainsString('x&lt;y', $message);
                return true;
            }));

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent(
            'login',
            user: "a\xEF\xBF\xBEb\xEF\xBF\xBF",
            comments: "x<y\xEF\xBF\xEF\xBF\xBE\xBE",
        ));
    }

    public function testGeneratedPayloadIsWellFormedXmlAndStripsNonCharacters(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $captured = '';
        $writer->expects($this->once())
            ->method('writeMessage')
            ->willReturnCallback(function (string $message) use (&$captured): bool {
                $captured = $message;
                return true;
            });

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent(
            'patient-record-select',
            user: "alice\xEF\xBF\xBE\x00<&>\"\xC3\x28",
            patientId: 42,
            comments: "note\xEF\xBF\xBF\x00<&>\"\xC3\x28",
        ));

        $bomPos = strpos($captured, "\xEF\xBB\xBF");
        $this->assertNotFalse($bomPos);
        $xml = substr($captured, $bomPos + 3);

        $this->assertStringNotContainsString("\xEF\xBF\xBE", $xml);
        $this->assertStringNotContainsString("\xEF\xBF\xBF", $xml);
        $this->assertStringNotContainsString("\x00", $xml);
        $this->assertStringContainsString("\xEF\xBF\xBD", $xml);

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            $this->assertTrue($dom->loadXML($xml), 'ATNA payload must be well-formed XML 1.0');
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function testWriterFailureDoesNotThrow(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->willReturn(false);

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login', user: 'admin'));
    }

    public function testCommentsDetailIsOmittedWhenEmptyAndIncludedWhenPresent(): void
    {
        $messages = [];
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->exactly(2))
            ->method('writeMessage')
            ->willReturnCallback(function (string $message) use (&$messages): bool {
                $messages[] = $message;
                return true;
            });

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'emr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login', user: 'admin', comments: ''));
        $sink->record($this->createEvent('login', user: 'admin', comments: 'c2VjcmV0'));

        $this->assertStringNotContainsString('type="Comments"', $messages[0]);
        $this->assertStringContainsString('<ParticipantObjectDetail type="Comments" value="c2VjcmV0" />', $messages[1]);
    }

    public function testSyslogHostnameIsCappedAt255Bytes(): void
    {
        $captured = '';
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->willReturnCallback(function (string $message) use (&$captured): bool {
                $captured = $message;
                return true;
            });

        $longHost = str_repeat('a', 300) . '.example.com';
        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: $longHost,
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('login', user: 'admin'));

        $parts = explode(' ', $captured, 4);
        $this->assertCount(4, $parts);
        $this->assertSame(255, strlen($parts[2]));
        $this->assertSame(str_repeat('a', 255), $parts[2]);
    }

    public function testCsrfTokenIsRedactedFromExportedComments(): void
    {
        $captured = '';
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->willReturnCallback(function (string $message) use (&$captured): bool {
                $captured = $message;
                return true;
            });

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'openemr.example.com',
            serverAddress: '192.168.1.1',
        );

        $comment = base64_encode('/interface/billing/claims.php?status=all&csrf_token_form=live-secret&page=2');
        $sink->record($this->createEvent('http-request-select', user: 'admin', comments: $comment));

        $this->assertStringNotContainsString(base64_encode('live-secret'), $captured);
        $this->assertDoesNotMatchRegularExpression('/value="[^"]*live-secret/', $captured);
        Preg::match('/type="Comments" value="([^"]*)"/', $captured, $matches);
        $this->assertArrayHasKey(1, $matches);
        $exported = Base64::decode($matches[1] ?? "", true);
        $this->assertSame('/interface/billing/claims.php?status=all&csrf_token_form=REDACTED&page=2', $exported);
    }

    #[DataProvider('sensitiveQueryProvider')]
    public function testSensitiveQueryValuesAreRedacted(string $plain, string $expected): void
    {
        $this->assertSame($expected, $this->exportedComment($plain));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sensitiveQueryProvider(): array
    {
        return [
            'percent-encoded csrf name' => [
                '/interface/x.php?csrf%5Ftoken_form=live-secret&page=2',
                '/interface/x.php?csrf%5Ftoken_form=REDACTED&page=2',
            ],
            'dots become underscores' => [
                '/interface/x.php?csrf.token.form=live-secret',
                '/interface/x.php?csrf.token.form=REDACTED',
            ],
            'pluses become underscores' => [
                '/interface/x.php?csrf+token+form=live-secret',
                '/interface/x.php?csrf+token+form=REDACTED',
            ],
            'leading encoded space' => [
                '/interface/x.php?%20csrf_token_form=live-secret',
                '/interface/x.php?%20csrf_token_form=REDACTED',
            ],
            'amp and semicolon separators' => [
                '/interface/x.php?code=99213&amp;password=secret;csrf_token_js=abc',
                '/interface/x.php?REDACTED',
            ],
            'credential keys and a billing code' => [
                '/a.php?code=99213&passwd=w&pwd=x&secret=s&token=t&access_token=a&refresh_token=r&client_secret=c&api_key=k&csrf_token_api=z',
                '/a.php?code=99213&passwd=REDACTED&pwd=REDACTED&secret=REDACTED&token=REDACTED&access_token=REDACTED&refresh_token=REDACTED&client_secret=REDACTED&api_key=REDACTED&csrf_token_api=REDACTED',
            ],
            'fragment is not part of the value' => [
                '/a.php?csrf_token_form=secret#kept',
                '/a.php?csrf_token_form=REDACTED#kept',
            ],
            'billing code alone stays' => [
                '/interface/billing/sl_eob_search.php?code=99213',
                '/interface/billing/sl_eob_search.php?code=99213',
            ],
            'value containing equals signs such as base64 padding' => [
                '/a.php?token=c2VjcmV0==&page=1',
                '/a.php?token=REDACTED&page=1',
            ],
            'value containing embedded equals sign' => [
                '/a.php?access_token=abc=def',
                '/a.php?access_token=REDACTED',
            ],
            'uppercase html amp entity separator' => [
                '/a.php?code=99213&AMP;password=live-secret',
                '/a.php?REDACTED',
            ],
            'leading plus decoded as whitespace' => [
                '/a.php?+csrf_token_form=live-secret&++password=live-secret',
                '/a.php?+csrf_token_form=REDACTED&++password=REDACTED',
            ],
            'unclosed bracket normalized to underscore' => [
                '/a.php?csrf[token_form=live-secret&csrf%5Btoken_form=live-secret',
                '/a.php?REDACTED',
            ],
            'array syntax credential keys' => [
                '/a.php?password[]=live-secret&password[0]=live-secret',
                '/a.php?REDACTED',
            ],
            'null byte truncation in key' => [
                '/a.php?password%00foo=live-secret',
                '/a.php?REDACTED',
            ],
            'nested query string inside non-sensitive parameter value' => [
                '/a.php?redirect=/login.php?csrf_token_form=live-secret&page=1',
                '/a.php?redirect=/login.php?csrf_token_form=REDACTED&page=1',
            ],
            'percent-encoded nested query string' => [
                '/a.php?redirect=%2Flogin.php%3Fpassword%3Dlive-secret&page=1',
                '/a.php?redirect=%2Flogin.php%3Fpassword%3DREDACTED&page=1',
            ],
            'twice-encoded nested query string' => [
                '/a.php?next=' . rawurlencode('/b.php?redirect=' . rawurlencode('/login.php?token=live-secret')),
                '/a.php?next=' . rawurlencode('/b.php?redirect=' . rawurlencode('/login.php?token=REDACTED')),
            ],
            'directly twice-encoded nested query string' => [
                '/a.php?redirect=' . rawurlencode(rawurlencode('/login.php?password=live-secret')),
                '/a.php?redirect=' . rawurlencode(rawurlencode('/login.php?password=REDACTED')),
            ],
            'twice-encoded segment beside a once-encoded one' => [
                '/a.php?redirect=' . rawurlencode(rawurlencode('password=live-secret') . '&page=1'),
                '/a.php?REDACTED',
            ],
            'direct encoding past the limit is redacted' => [
                '/a.php?a=' . rawurlencode(rawurlencode(rawurlencode(rawurlencode('password=live-secret')))),
                '/a.php?a=' . rawurlencode(rawurlencode(rawurlencode('REDACTED'))),
            ],
            'whitespace after a question mark' => [
                '/a.php? password=live-secret',
                '/a.php? password=REDACTED',
            ],
            'whitespace after a later question mark' => [
                '/a.php?foo=1&bar? csrf_token_form=live-secret',
                '/a.php?foo=1&bar? csrf_token_form=REDACTED',
            ],
            'encoded nested query without a credential stays' => [
                '/a.php?redirect=%2fb.php%3fcode%3d99213',
                '/a.php?redirect=%2fb.php%3fcode%3d99213',
            ],
            'encoded nesting past the limit is redacted' => [
                '/a.php?a=' . rawurlencode('b=' . rawurlencode('c=' . rawurlencode('d=' . rawurlencode('password=live-secret')))),
                '/a.php?a=' . rawurlencode('b=' . rawurlencode('c=' . rawurlencode('d=REDACTED'))),
            ],
            'run of question marks without an equals sign' => [
                str_repeat('?', 2000) . ' x=1&token=live-secret',
                str_repeat('?', 2000) . ' x=1&token=REDACTED',
            ],
            'literal question mark before an encoded credential' => [
                '/a.php?redirect=/b.php?password%3Dlive-secret',
                '/a.php?redirect=%2Fb.php%3Fpassword%3DREDACTED',
            ],
            'semicolon inside a sensitive value' => [
                '/a.php?password=abc;live-secret',
                '/a.php?REDACTED',
            ],
            'semicolon inside a sensitive value before another pair' => [
                '/a.php?password=abc;live-secret&page=1',
                '/a.php?REDACTED',
            ],
            'encoded space inside a decoded nested credential' => [
                '/a.php?next=%2Fp%3Fpassword%3Dabc%20live-secret',
                '/a.php?next=%2Fp%3Fpassword%3DREDACTED',
            ],
            'plus sign inside a decoded nested credential' => [
                '/a.php?next=%2Fp%3Fpassword%3Dabc+live-secret',
                '/a.php?next=%2Fp%3Fpassword%3DREDACTED',
            ],
            'semicolon continuation before another pair' => [
                '/a.php?password=abc;live-secret;page=1',
                '/a.php?REDACTED',
            ],
            'semicolon before a credential in a decoded nested query' => [
                '/a.php?next=%2Fp%3Fcode%3D99213%3Bpassword%3Dlive-secret',
                '/a.php?REDACTED',
            ],
            'encoded amp entity before a credential in a decoded nested query' => [
                '/a.php?next=%2Fp%3Fcode%3D99213%26amp%3Bpassword%3Dlive-secret',
                '/a.php?REDACTED',
            ],
            'leading encoded ampersand before a decoded nested credential' => [
                '/a.php?next=%26password%3Dlive-secret',
                '/a.php?REDACTED',
            ],
            'consecutive semicolons inside a sensitive value' => [
                '/a.php?password=abc;;live-secret&page=1',
                '/a.php?REDACTED',
            ],
            'registration binds are not exported' => [
                "INSERT INTO `oauth_clients` (`client_id`, `registration_token`) VALUES (?, ?) ('abc','live-secret')",
                "INSERT INTO `oauth_clients` (`client_id`, `registration_token`) VALUES (?, ?) ('REDACTED')",
            ],
            'rotation binds are not exported' => [
                "UPDATE `oauth_clients` SET `registration_token` = ? WHERE `client_id` = ? AND `registration_token` = ? ('new','abc','old')",
                "UPDATE `oauth_clients` SET `registration_token` = ? WHERE `client_id` = ? AND `registration_token` = ? ('REDACTED')",
            ],
            'registration binds after an earlier quoted list are not exported' => [
                "SELECT * FROM oauth_clients WHERE grant_type IN ('authorization_code') AND registration_token = ? ('live-secret')",
                "SELECT * FROM oauth_clients WHERE grant_type IN ('authorization_code') AND registration_token = ? ('REDACTED')",
            ],
            'encoded hash inside a value after an equals sign in the path' => [
                'https://host/path=1/a.php?password=abc%23s3cr3t%3F1',
                'REDACTED',
            ],
            'encoded hash inside a nested value' => [
                '/a.php?redirect=/login.php?password=abc%23s3cr3t%3F1',
                '/a.php?REDACTED',
            ],
            'twice encoded hash inside a nested value' => [
                '/a.php?next=%252Fp%253Fpassword=abc%2523s3cr3t',
                '/a.php?REDACTED',
            ],
            'encoded ampersand inside an encoded credential name value' => [
                'https://host/path=1/a.php?access%5Ftoken=abc%26s3cr3t%3D1',
                'REDACTED',
            ],
            'fully encoded query in a bound value' => [
                "INSERT INTO pnotes (body) VALUES (?) ('%2Fp%3Fpassword%3Dlive-tok%26a%3D1')",
                "INSERT INTO pnotes (body) VALUES (?) ('REDACTED')",
            ],
            'other binds stay' => [
                "UPDATE oauth_clients SET is_enabled = ? WHERE client_id = ? ('1','abc')",
                "UPDATE oauth_clients SET is_enabled = ? WHERE client_id = ? ('1','abc')",
            ],
            'equals sign in url path before sensitive query parameter' => [
                'https://host/path=1/a.php?password=live-secret',
                'https://host/path=1/a.php?password=REDACTED',
            ],
            'sensitive parameter value containing question mark' => [
                '/a.php?password=abc?def&page=1',
                '/a.php?password=REDACTED&page=1',
            ],
            'literal question mark inside sensitive array key brackets' => [
                '/a.php?password[?]=live-secret&csrf_token_form[a?b]=live-secret',
                '/a.php?REDACTED',
            ],
            'null byte followed by literal question mark in scalar sensitive key' => [
                '/a.php?csrf_token_form%00?x=live-secret&password%00?x=live-secret',
                '/a.php?REDACTED',
            ],
            'percent-encoded brackets with literal question mark' => [
                '/a.php?password%5B?%5D=live-secret&password[?%5D=live-secret&password%5B?]=live-secret',
                '/a.php?REDACTED',
            ],
            'nested brackets with literal question mark' => [
                '/a.php?password[?a[b]=live-secret&password[a?b[c]=live-secret',
                '/a.php?REDACTED',
            ],
            'bracketed key holding a semicolon' => [
                '/a.php?password[;]=live-secret',
                '/a.php?REDACTED',
            ],
            'encoded bracketed key holding a semicolon' => [
                '/a.php?password%5B;%5D=live-secret',
                '/a.php?REDACTED',
            ],
            'semicolon after a closed bracketed key' => [
                '/a.php?password[a;b];x=live-secret',
                '/a.php?REDACTED',
            ],
            'semicolon suffix of a sensitive value' => [
                '/a.php?password=abc;page=live-secret',
                '/a.php?REDACTED',
            ],
            'encoded ampersand inside a sensitive value' => [
                'https://host/path=1/a.php?password=abc%26live-secret%3Dfoo',
                'REDACTED',
            ],
            'encoded ampersand inside a nested sensitive value' => [
                'x=/b.php?password%3Dabc%26live-secret%3Dfoo',
                'REDACTED',
            ],
            'question mark inside a later bracketed key' => [
                '/a.php?csrf_token_form=abc;password[a;b?c]=live-secret',
                '/a.php?REDACTED',
            ],
            'bracket after a closed bracketed key' => [
                '/a.php?password[a];x[0]=live-secret',
                '/a.php?REDACTED',
            ],
            'nested url with an encoded question mark and a literal equals sign' => [
                '/a.php?next=%2Fp%3Fpassword=live-secret',
                '/a.php?next=%2Fp%3Fpassword%3DREDACTED',
            ],
            'nested csrf name after an encoded question mark' => [
                '/a.php?next=%2Fp%3Fcsrf_token_form=live-secret&page=1',
                '/a.php?next=%2Fp%3Fcsrf_token_form%3DREDACTED&page=1',
            ],
            'nested url with an encoded question mark and no credential' => [
                '/a.php?next=%2Fp%3Fpage=1&x=2',
                '/a.php?next=%2Fp%3Fpage=1&x=2',
            ],
            'twice-encoded nested key with a literal equals sign' => [
                '/a.php?next=%252Fp%253Fpassword=live-secret',
                '/a.php?next=%252Fp%253Fpassword%253DREDACTED',
            ],
            'NUL in the path before a NUL key' => [
                '/a%00/b.php?password%00;x=live-secret',
                '/a%00/b.php?REDACTED',
            ],
            'decoded space in a nested bracketed key' => [
                '/a.php?next=%2Fp%3Fapi%20key%5B%3Ba%5Bb%5D%3Dlive-secret',
                '/a.php?REDACTED',
            ],
            'request line keeps its trailing text' => [
                'GET /a.php?password=abc;def&flag&password[;]=live-secret HTTP/1.1',
                'GET /a.php?REDACTED HTTP/1.1',
            ],
            'fragment stays after a redacted query' => [
                '/a.php?password[;]=live-secret#kept',
                '/a.php?REDACTED#kept',
            ],
            'credential before a later question mark' => [
                'password=live-secret&redirect=/a.php?foo[0]=1',
                'REDACTED',
            ],
            'credential before an html ampersand and a later question mark' => [
                'password=live-secret&amp;redirect=/login.php?page=1',
                'REDACTED',
            ],
            'encoded credential before a later question mark' => [
                'x=%2Fb.php%3Fpassword%3Dabc%26live-secret%3Dfoo&y=/c.php?p=1',
                'REDACTED',
            ],
            'ambiguous credential before a question mark in its value' => [
                'password[;]=live-secret?x',
                'REDACTED',
            ],
            'unclosed bracket in an api key' => [
                '/a.php?api[key=abc;page=live-secret',
                '/a.php?REDACTED',
            ],
            'encoded unclosed bracket in an api key' => [
                '/a.php?redirect=%2Fb.php%3Fapi%5Bkey%3Dabc%26live-secret%3Dfoo',
                '/a.php?REDACTED',
            ],
            'sql binds holding an encoded ambiguous credential' => [
                "UPDATE pnotes SET body = ? ('redirect=%2Fp%3Fpassword%3Dlive-secret%26a%3D1')",
                "UPDATE pnotes SET body = ? ('REDACTED')",
            ],
            'sql placeholders stay when a bind mentions secretions' => [
                "UPDATE form_soap SET subjective = ? WHERE id = ? ('secretions; mild','42')",
                "UPDATE form_soap SET subjective = ? WHERE id = ? ('secretions; mild','42')",
            ],
            'sql text mentioning secretions stays' => [
                "UPDATE form_soap SET subjective='bronchial secretions; mild' WHERE id=42",
                "UPDATE form_soap SET subjective='bronchial secretions; mild' WHERE id=42",
            ],
            'delete request line with a bracketed credential key' => [
                'DELETE /a.php?password[;]=live-secret HTTP/1.1',
                'DELETE /a.php?REDACTED HTTP/1.1',
            ],
            'delete request line with a semicolon suffix' => [
                'DELETE /a.php?password=abc;page=live-secret HTTP/1.1',
                'DELETE /a.php?REDACTED HTTP/1.1',
            ],
            'sql text holding an ambiguous credential and no binds' => [
                "UPDATE pnotes SET body='/a.php?password[;]=live-secret' WHERE id=42",
                'REDACTED',
            ],
            'credential after whitespace following a query' => [
                '/a.php?page=1 ;password=live-secret',
                'REDACTED',
            ],
            'credential after an html ampersand following a query' => [
                '/a.php?page=1 &amp;password=live-secret',
                'REDACTED',
            ],
            'plain credential after a fragment' => [
                '/a.php?page=1;a=2#frag&password=live-secret',
                '/a.php?REDACTED#frag&password=REDACTED',
            ],
            'ambiguous credential after whitespace following a query' => [
                '/a.php?page=1 ;password[;]=live-secret',
                'REDACTED',
            ],
            'ambiguous query without a credential stays' => [
                '/a.php?items[0]=1;page=2',
                '/a.php?items[0]=1;page=2',
            ],
            'portal service_auth query parameter is redacted' => [
                '/portal/account/account.php?action=verify&service_auth=secret-auth-val',
                '/portal/account/account.php?action=verify&service_auth=REDACTED',
            ],
            'ambiguous portal service.auth query is redacted' => [
                '/portal/account/account.php?service.auth[;]=s3cr3t-val',
                '/portal/account/account.php?REDACTED',
            ],
            'portal forward query parameter is redacted' => [
                '/portal/index.php?forward=secret-forward-token&site=default',
                '/portal/index.php?forward=REDACTED&site=default',
            ],
            'portal forward_email_verify query parameter is redacted' => [
                '/portal/index.php?forward_email_verify=secret-verify-val',
                '/portal/index.php?forward_email_verify=REDACTED',
            ],
            'onetime_auth SQL bind values are redacted' => [
                "INSERT INTO onetime_auth (pid, onetime_token, onetime_pin) VALUES (?, ?, ?) ('tok-123','9876')",
                "INSERT INTO onetime_auth (pid, onetime_token, onetime_pin) VALUES (?, ?, ?) ('REDACTED')",
            ],
            'deeply nested question marks do not recurse or exhaust memory' => [
                '/a.php?' . str_repeat('a=?', 5000) . 'password=live-secret',
                '/a.php?' . str_repeat('a=?', 5000) . 'password=REDACTED',
            ],
        ];
    }

    public function testEncodedCredentialUrlInSqlBindIsRedacted(): void
    {
        $this->assertSame(
            "INSERT INTO pnotes (body) VALUES (?) ('REDACTED')",
            $this->exportedComment("INSERT INTO pnotes (body) VALUES (?) ('%2Fp%3Fpassword%3Dlive-secret')"),
        );
        $this->assertSame(
            "UPDATE pnotes p SET pid = ?, body = ? ('REDACTED')",
            $this->exportedComment("UPDATE pnotes p SET pid = ?, body = ? (42,'%2Fp%3Fpassword%3Dlive-secret')"),
        );
        $this->assertSame(
            "INSERT INTO pnotes (body) VALUES (?) ('%2Fp%3Fcode%3D99213')",
            $this->exportedComment("INSERT INTO pnotes (body) VALUES (?) ('%2Fp%3Fcode%3D99213')"),
        );
    }

    private function exportedComment(string $plain): string
    {
        $captured = '';
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects($this->once())
            ->method('writeMessage')
            ->willReturnCallback(function (string $message) use (&$captured): bool {
                $captured = $message;
                return true;
            });

        $sink = new AtnaSink(
            clock: $this->clock,
            writer: $writer,
            host: 'audit.example.com',
            serverName: 'openemr.example.com',
            serverAddress: '192.168.1.1',
        );

        $sink->record($this->createEvent('http-request-select', user: 'admin', comments: base64_encode($plain)));

        Preg::match('/type="Comments" value="([^"]*)"/', $captured, $matches);
        $this->assertArrayHasKey(1, $matches);
        $exported = $matches[1] ?? null;
        $this->assertIsString($exported);

        return Base64::decode($exported, true);
    }
}
