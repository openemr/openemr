<?php

/**
 * ATNA syslog uses RFC 5425 octet counting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\Atna\TcpWriter;
use PHPUnit\Framework\TestCase;

final class AtnaFrameTest extends TestCase
{
    public function testFramePrefixesTheOctetCount(): void
    {
        $message = '<13>1 IHE+RFC-3881';
        $framed = TcpWriter::frame($message);

        $this->assertSame(strlen($message) . ' ' . $message, $framed);
    }

    public function testAnEmptyMessageIsNotAZeroFrame(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TcpWriter::frame('');
    }

    public function testWriteMessageRejectsEmptyInputWithoutConnecting(): void
    {
        $connected = false;
        $writer = new TcpWriter(
            '127.0.0.1',
            6514,
            '',
            '',
            static function () use (&$connected): false {
                $connected = true;
                return false;
            }
        );

        $this->assertFalse($writer->writeMessage(''));
        $this->assertFalse($connected);
    }

    public function testWriteMessageReturnsFalseWhenConnectionFails(): void
    {
        $seenAddress = null;
        $writer = new TcpWriter(
            'audit.example.test',
            6514,
            '',
            '',
            static function (string $address) use (&$seenAddress): false {
                $seenAddress = $address;
                return false;
            }
        );

        $this->assertFalse($writer->writeMessage('<13>1 IHE+RFC-3881'));
        $this->assertSame('tls://audit.example.test:6514', $seenAddress);
    }

    public function testWriteMessageWritesOctetCountedFrameToStream(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$client, $server] = $pair;

        $writer = new TcpWriter(
            'audit.example.test',
            6514,
            '',
            '',
            static fn () => $client
        );

        $message = '<13>1 IHE+RFC-3881';
        $this->assertTrue($writer->writeMessage($message));

        $received = stream_get_contents($server);
        fclose($server);

        $this->assertSame(strlen($message) . ' ' . $message, $received);
    }

    public function testWriteMessageReturnsFalseWithoutNoticeWhenPeerResets(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$client, $server] = $pair;
        fclose($server);

        $writer = new TcpWriter(
            'audit.example.test',
            6514,
            '',
            '',
            static fn () => $client
        );

        $notices = [];
        set_error_handler(static function (int $severity, string $message) use (&$notices): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            $notices[] = [$severity, $message];
            return true;
        });

        try {
            $result = $writer->writeMessage(str_repeat('<13>1 IHE+RFC-3881', 1024));
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);
        $this->assertSame([], $notices);
    }

    public function testFrameCountsOctetsNotUtf8Characters(): void
    {
        $message = "<13>1 - \xEF\xBB\xBF<AuditMessage>\xF0\x9F\x94\x92</AuditMessage>";
        $framed = TcpWriter::frame($message);

        // 44 UTF-8 bytes vs 39 UTF-8 code points (3-byte BOM + 4-byte emoji)
        $this->assertSame('44 ' . $message, $framed);
    }
}
