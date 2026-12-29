<?php

/**
 * Isolated tests for BillingClaimBatch
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Isolated\Billing;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use OpenEMR\Billing\BillingProcessor\BillingClaimBatch;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\ManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Isolated tests for BillingClaimBatch class
 * Uses a stub to avoid file system and database dependencies
 */
final class BillingClaimBatchTest extends TestCase
{
    public function testConstructorInitializesProperties(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $this->assertIsString($batch->getBatFilename());
        $this->assertStringEndsWith('.txt', $batch->getBatFilename());
        $this->assertIsString($batch->getBatContent());
        $this->assertEmpty($batch->getBatContent());
    }

    public function testConstructorWithCustomExtension(): void
    {
        $batch = new BillingClaimBatchStub('.edi', []);

        $this->assertStringEndsWith('.edi', $batch->getBatFilename());
    }

    public function testGetAndSetClaims(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $this->assertIsArray($batch->getClaims());
        $this->assertEmpty($batch->getClaims());

        $claims = ['claim1', 'claim2'];
        $batch->setClaims($claims);

        $this->assertEquals($claims, $batch->getClaims());
    }

    public function testAddClaim(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $batch->addClaim('claim1');
        $this->assertCount(1, $batch->getClaims());

        $batch->addClaim('claim2');
        $this->assertCount(2, $batch->getClaims());

        $claims = $batch->getClaims();
        $this->assertEquals('claim1', $claims[0]);
        $this->assertEquals('claim2', $claims[1]);
    }

    public function testGetBatContent(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $content = $batch->getBatContent();
        $this->assertIsString($content);
    }

    public function testGetAndSetBatFilename(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $originalFilename = $batch->getBatFilename();
        $this->assertNotEmpty($originalFilename);

        $newFilename = 'custom-filename.txt';
        $batch->setBatFilename($newFilename);

        $this->assertEquals($newFilename, $batch->getBatFilename());
    }

    public function testGetAndSetBatFiledir(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $originalDir = $batch->getBatFiledir();
        $this->assertIsString($originalDir);

        $newDir = '/custom/path';
        $batch->setBatFiledir($newDir);

        $this->assertEquals($newDir, $batch->getBatFiledir());
    }

    public function testGetBatIcn(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $icn = $batch->getBatIcn();
        $this->assertIsString($icn);
        $this->assertNotEmpty($icn);
    }

    public function testFilenameFormat(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $filename = $batch->getBatFilename();

        // Filename should match pattern: YYYY-mm-dd-HHiiss-batch-<8hex>.txt
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}-\d{6}-batch-[a-f0-9]{8}\.txt$/', $filename);
    }

    public function testBatchWithValidateAction(): void
    {
        $mockClaim = new BillingClaimStub(
            '1-2',
            ['partner' => 'P1', 'payer' => 'P100'],
            'validate'
        );

        $context = ['claims' => [$mockClaim]];
        $batch = new BillingClaimBatchStub('.txt', $context);

        // When validating, ICN should be '000000001'
        $this->assertEquals('000000001', $batch->getBatIcn());
    }

    public function testAppendClaimWithHcfaText(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $hcfaText = "HCFA claim text content";
        $batch->append_claim($hcfaText, true);

        $content = $batch->getBatContent();
        $this->assertStringContainsString($hcfaText, $content);
    }

    public function testExtractUniqueX12PartnersFromClaims(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $claim1 = new SimpleBillingClaimMock(['partner' => 'PARTNER_A', 'payer' => 'P100'], 'generate');
        $claim2 = new SimpleBillingClaimMock(['partner' => 'PARTNER_A', 'payer' => 'P200'], 'generate');
        $claim3 = new SimpleBillingClaimMock(['partner' => 'PARTNER_B', 'payer' => 'P300'], 'generate');

        $claims = [$claim1, $claim2, $claim3];

        $unique = $batch->extractUniqueX12PartnersPublic($claims);

        $this->assertIsArray($unique);
        $this->assertCount(2, $unique);
        $this->assertContains('PARTNER_A', $unique);
        $this->assertContains('PARTNER_B', $unique);
    }

    public function testExtractUniqueX12PartnersWithSinglePartner(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $claim1 = new SimpleBillingClaimMock(['partner' => 'PARTNER_X', 'payer' => 'P100'], 'generate');
        $claim2 = new SimpleBillingClaimMock(['partner' => 'PARTNER_X', 'payer' => 'P200'], 'generate');

        $claims = [$claim1, $claim2];

        $unique = $batch->extractUniqueX12PartnersPublic($claims);

        $this->assertIsArray($unique);
        $this->assertCount(1, $unique);
        $this->assertContains('PARTNER_X', $unique);
    }

    public function testExtractUniqueX12PartnersWithEmptyArray(): void
    {
        $batch = new BillingClaimBatchStub('.txt', []);

        $unique = $batch->extractUniqueX12PartnersPublic([]);

        $this->assertIsArray($unique);
        $this->assertEmpty($unique);
    }

    public function testWriteBatchFileStoresInSharedStorageUnderEdi(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $batch = new BillingClaimBatchStub('.txt', []);
        $batch->setStorageManager($storageManager);
        $batch->setBatContent('ISA*00*BATCH~');

        $this->assertTrue($batch->write_batch_file());
        $this->assertNull($batch->getExportError());
        $this->assertTrue($flysystem->fileExists('edi/' . $batch->getBatFilename()));
        $this->assertSame('ISA*00*BATCH~', $flysystem->read('edi/' . $batch->getBatFilename()));
    }

    public function testWriteBatchFileDisambiguatesOnFilenameCollision(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $flysystem->write('edi/2026-12-29-120000-batch.txt', 'EXISTING-BATCH');

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $batch = new BillingClaimBatchStub('.txt', []);
        $batch->setStorageManager($storageManager);
        $batch->setBatFilename('2026-12-29-120000-batch.txt');
        $batch->setBatContent('NEW-BATCH');

        $this->assertTrue($batch->write_batch_file());
        $this->assertNotSame('2026-12-29-120000-batch.txt', $batch->getBatFilename());
        $this->assertSame('EXISTING-BATCH', $flysystem->read('edi/2026-12-29-120000-batch.txt'));
        $this->assertSame('NEW-BATCH', $flysystem->read('edi/' . $batch->getBatFilename()));
    }

    public function testWriteBatchFileFailureReturnsFalse(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(false);
        $filesystem->method('write')->willThrowException(UnableToWriteFile::atLocation('edi/test.txt', 'disk full'));

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($filesystem);

        $batch = new BillingClaimBatchStub('.txt', []);
        $batch->setStorageManager($storageManager);
        $batch->setBatContent('ISA*00*FAIL~');

        $this->assertFalse($batch->write_batch_file());
    }

    public function testWriteBatchFileOptionalExportFailureKeepsStoredBatch(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $batch = new BillingClaimBatchStub('.txt', []);
        $batch->setStorageManager($storageManager);
        $batch->setBatFiledir(sys_get_temp_dir() . '/nonexistent-dir-' . bin2hex(random_bytes(6)));
        $batch->setBatContent('ISA*00*EXPORT-WARN~');

        $this->assertTrue($batch->write_batch_file());
        $this->assertNotNull($batch->getExportError());
        $this->assertSame('ISA*00*EXPORT-WARN~', $flysystem->read('edi/' . $batch->getBatFilename()));
    }

    public function testWriteTempPreviewStoresPdfUnderEdiTmp(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $batch = new BillingClaimBatchStub('.pdf', []);
        $batch->setStorageManager($storageManager);

        $this->assertTrue($batch->writeTempPreview('%PDF-1.4 preview'));
        $this->assertTrue($flysystem->fileExists('edi/tmp/' . $batch->getBatFilename()));
        $this->assertSame('%PDF-1.4 preview', $flysystem->read('edi/tmp/' . $batch->getBatFilename()));
    }
}
