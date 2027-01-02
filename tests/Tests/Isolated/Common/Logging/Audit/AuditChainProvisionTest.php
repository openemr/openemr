<?php

/**
 * Tests for audit chain provisioning and archived key listing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\AuditChainKey;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AuditChainProvisionTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/oe-chain-provision-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/documents/logs_and_misc', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testARetainedAnchorSignedByALostKeyIsNotReady(): void
    {
        $lost = str_repeat('a', 64);
        $genesis = AuditChain::genesis();
        $retained = [
            'log_id' => '0',
            'chain' => $genesis,
            'mac' => AuditChain::anchorMac('0', $genesis, $lost),
            'epoch' => '',
        ];
        $inserted = [];
        $ready = AuditChainKey::provision(
            $this->root,
            false,
            static function (string $sql, array $values) use (&$inserted): void {
                $inserted = $values;
            },
            static fn (): array => $retained,
        );

        self::assertFalse($ready);
        self::assertSame([], $inserted);
        self::assertFileDoesNotExist($this->root . '/documents/logs_and_misc/audit-chain.key');
    }

    public function testAnAnchorSignedByTheCurrentKeyIsReady(): void
    {
        $key = str_repeat('b', 64);
        file_put_contents($this->root . '/documents/logs_and_misc/audit-chain.key', $key);
        $values = AuditChain::genesisAnchorValues($key);
        $ready = AuditChainKey::provision(
            $this->root,
            false,
            static function (string $sql, array $values): void {
            },
            static fn (): array => [
                'log_id' => 0,
                'chain' => $values[0],
                'mac' => $values[1],
                'epoch' => null,
            ],
        );

        self::assertTrue($ready);
    }

    public function testAMissingAnchorIsNotReady(): void
    {
        $ready = AuditChainKey::provision(
            $this->root,
            false,
            static function (string $sql, array $values): void {
            },
            static fn (): ?array => null,
        );

        self::assertFalse($ready);
    }

    public function testArchivedKeysAreListedWhenTheSitePathHasBrackets(): void
    {
        $site = $this->root . '/openemr[1]';
        mkdir($site . '/documents/logs_and_misc', 0777, true);
        $archive = $site . '/documents/logs_and_misc/audit-chain.' . str_repeat('c', 64) . '.key';
        file_put_contents($archive, str_repeat('d', 64));
        file_put_contents($site . '/documents/logs_and_misc/audit-chain.key', str_repeat('e', 64));

        self::assertTrue(AuditChainKey::hasArchive($site));
        self::assertSame([$archive], AuditChainKey::archiveFiles($site));
    }

    public function testInterruptedKeyFilesAreListed(): void
    {
        $dir = $this->root . '/documents/logs_and_misc';
        $tmp = $dir . '/audit-chain.key.abcd1234.tmp';
        $archiveTmp = $dir . '/audit-chain.' . str_repeat('a', 64) . '.key.abcd1234.tmp';
        $staged = $dir . '/audit-chain.abcd1234.staged';
        $stagedTmp = $dir . '/audit-chain.abcd1234.staged.abcd1234.tmp';
        file_put_contents($tmp, 'tmp');
        file_put_contents($archiveTmp, 'tmp');
        file_put_contents($staged, 'staged');
        file_put_contents($stagedTmp, 'staged-tmp');
        file_put_contents($dir . '/audit-chain.key', str_repeat('f', 64));

        self::assertSame([$archiveTmp, $staged, $stagedTmp, $tmp], AuditChainKey::interruptedFiles($this->root));
    }
}
