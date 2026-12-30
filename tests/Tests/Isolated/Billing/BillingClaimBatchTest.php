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

        // Filename should match pattern: YYYY-mm-dd-HHiiss-batch.txt
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}-\d{6}-batch\.txt$/', $filename);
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
}
