<?php

/**
 * Database test: X12 Direct creates a missing partner directory that it can write claim files to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\BillingProcessor\BillingLogger;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12Direct;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GeneratorX12DirectDirectoryTest extends TestCase
{
    /** Synthetic id, clear of the demo data. */
    private const X12_PARTNER = 99990061;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/x12-direct-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->root);
        $this->deletePartner();
    }

    protected function tearDown(): void
    {
        $this->deletePartner();
        (new Filesystem())->remove($this->root);
    }

    public function testAMissingDirectoryIsCreatedWritableAndPrivate(): void
    {
        $dir = $this->root . '/claims/partner';

        $messages = $this->setUpGenerator($dir);

        foreach ([$this->root . '/claims', $dir] as $created) {
            $this->assertDirectoryExists($created);
            $mode = fileperms($created);
            $this->assertSame(0700, $mode & 0700, 'The owner can list, write to and enter the directory');
            $this->assertSame(0, $mode & 0007, 'Other users have no access to claim files');
        }
        $this->assertNotContains('Could not create directory for X12 partner TEST X12 DIRECTORY', $messages);
    }

    public function testADirectoryThatCannotBeCreatedIsReported(): void
    {
        $file = $this->root . '/not-a-directory';
        (new Filesystem())->dumpFile($file, '');

        $messages = $this->setUpGenerator($file . '/partner');

        $this->assertContains('Could not create directory for X12 partner TEST X12 DIRECTORY', $messages);
    }

    /**
     * @return array<mixed> the messages shown to the biller
     */
    private function setUpGenerator(string $dir): array
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO x12_partners (id, name, x12_sftp_local_dir) VALUES (?, ?, ?)',
            [self::X12_PARTNER, 'TEST X12 DIRECTORY', $dir]
        );
        $logger = new BillingLogger();
        $generator = new GeneratorX12Direct(BillingProcessor::VALIDATE_ONLY);
        $generator->setLogger($logger);
        $generator->setup(['claims' => []]);

        $messages = $logger->bill_info();
        $this->assertIsArray($messages);

        return $messages;
    }

    private function deletePartner(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM x12_partners WHERE id = ?', [self::X12_PARTNER]);
    }
}
