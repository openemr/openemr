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
}
