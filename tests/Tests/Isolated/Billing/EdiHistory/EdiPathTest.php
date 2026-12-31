<?php

/**
 * Tests for the EDI history file path helper.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use OpenEMR\Billing\EdiHistory\EdiPath;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class EdiPathTest extends TestCase
{
    private string $root;
    private string $history;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/edipath-' . bin2hex(random_bytes(6));
        $this->history = $this->root . '/history';
        $fs = new Filesystem();
        $fs->mkdir([$this->history . '/f835', $this->history . '/tmp']);
        $fs->dumpFile($this->history . '/f835/remit.835', 'ISA');
        $fs->dumpFile($this->history . '/tmp/upload.835', 'ISA');
        $fs->dumpFile($this->root . '/outside.835', 'ISA');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testFileInTypeDirectoryIsAccepted(): void
    {
        self::assertSame(
            realpath($this->history . '/f835/remit.835'),
            EdiPath::fileInDirectory($this->history . '/f835/remit.835', $this->history)
        );
    }

    public function testFileInTmpDirectoryIsAccepted(): void
    {
        self::assertSame(
            realpath($this->history . '/tmp/upload.835'),
            EdiPath::fileInDirectory($this->history . '/tmp/upload.835', $this->history)
        );
    }

    public function testDotSegmentsInsideDirectoryResolve(): void
    {
        self::assertSame(
            realpath($this->history . '/f835/remit.835'),
            EdiPath::fileInDirectory($this->history . '/tmp/../f835/remit.835', $this->history)
        );
    }

    public function testFileOutsideDirectoryIsRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory($this->root . '/outside.835', $this->history));
    }

    public function testDotSegmentsLeavingDirectoryAreRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory($this->history . '/f835/../../outside.835', $this->history));
    }

    public function testSiblingDirectoryWithSamePrefixIsRefused(): void
    {
        $fs = new Filesystem();
        $fs->dumpFile($this->root . '/history-old/remit.835', 'ISA');
        self::assertNull(EdiPath::fileInDirectory($this->root . '/history-old/remit.835', $this->history));
    }

    public function testSymlinkPointingOutsideIsRefused(): void
    {
        $link = $this->history . '/f835/link.835';
        if (!@symlink($this->root . '/outside.835', $link)) {
            self::markTestSkipped('symlinks are not available');
        }
        self::assertNull(EdiPath::fileInDirectory($link, $this->history));
    }

    public function testDirectoryItselfIsRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory($this->history . '/f835', $this->history));
    }

    public function testMissingFileIsRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory($this->history . '/f835/none.835', $this->history));
    }

    public function testStreamWrapperIsRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory('file://' . $this->history . '/f835/remit.835', $this->history));
    }

    public function testEmptyArgumentsAreRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory('', $this->history));
        self::assertNull(EdiPath::fileInDirectory($this->history . '/f835/remit.835', ''));
    }

    public function testNullByteIsRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory($this->history . "/f835/remit.835\0", $this->history));
    }

    public function testMissingDirectoryIsRefused(): void
    {
        self::assertNull(EdiPath::fileInDirectory($this->history . '/f835/remit.835', $this->root . '/none'));
    }

    public function testConstructorIsPrivate(): void
    {
        $ctor = (new \ReflectionClass(EdiPath::class))->getConstructor();
        self::assertNotNull($ctor);
        self::assertTrue($ctor->isPrivate());
    }
}
