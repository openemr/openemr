<?php

/**
 * A document's created notice is sent at once, or held until released.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\PatientDocuments;

use OpenEMR\Events\PatientDocuments\HeldDocumentNotice;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HeldDocumentNoticeTest extends TestCase
{
    /** Not held, a notice is sent as it is given, and releasing sends nothing more. */
    #[Test]
    public function aNoticeIsSentAtOnceUnlessHeld(): void
    {
        $sent = new \ArrayObject();
        $notice = new HeldDocumentNotice();

        $notice->send(static function () use ($sent): void {
            $sent->append('told');
        });
        self::assertCount(1, $sent);
        $notice->release();
        self::assertCount(1, $sent, 'nothing was held');
    }

    /** Held, the notice waits for release(), is sent once, and the next one goes at once again. */
    #[Test]
    public function aHeldNoticeIsSentOnceOnRelease(): void
    {
        $sent = new \ArrayObject();
        $tell = static function () use ($sent): void {
            $sent->append('told');
        };
        $notice = new HeldDocumentNotice();

        $notice->hold();
        $notice->send($tell);
        self::assertCount(0, $sent, 'held until release');
        $notice->release();
        self::assertCount(1, $sent);
        $notice->release();
        self::assertCount(1, $sent, 'sent only once');
        $notice->send($tell);
        self::assertCount(2, $sent, 'no longer held');
    }
}
