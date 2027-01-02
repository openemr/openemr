<?php

/**
 * Isolated test: a claim run is refused before any claim is marked as billed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\BillingClaimBatch;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\BillingProcessor\Tasks\AbstractGenerator;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHCFA;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHcfaPdf;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12Direct;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GeneratorRefusalTest extends TestCase
{
    private string $site;
    private mixed $previousSite;
    private bool $previousTranslation;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/claim-refusal-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->site . '/documents/edi');
        $globals = OEGlobalsBag::getInstance();
        $this->previousSite = $globals->get('OE_SITE_DIR');
        $globals->set('OE_SITE_DIR', $this->site);
        // There is no database here to translate from.
        $this->previousTranslation = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', $this->previousSite);
        OEGlobalsBag::getInstance()->set('disable_translation', $this->previousTranslation);
        (new Filesystem())->remove($this->site);
    }

    /**
     * @return array<string, array{class-string<AbstractGenerator>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fileGenerators(): array
    {
        return [
            'X12' => [GeneratorX12::class],
            'CMS-1500 text' => [GeneratorHCFA::class],
            'CMS-1500 PDF' => [GeneratorHcfaPdf::class],
        ];
    }

    /**
     * @param class-string<AbstractGenerator> $class
     */
    #[DataProvider('fileGenerators')]
    public function testARunThatCannotSaveItsFileIsRefused(string $class): void
    {
        $claims = [$this->claim('1'), $this->claim('1')];
        $this->assertNull((new $class(BillingProcessor::NORMAL))->refusalReason($claims));

        (new Filesystem())->remove($this->site . '/documents/edi');

        $this->assertNotNull((new $class(BillingProcessor::NORMAL))->refusalReason($claims));
        // Validate Only saves no file.
        $this->assertNull((new $class(BillingProcessor::VALIDATE_ONLY))->refusalReason($claims));
    }

    public function testClaimsOfTwoPartnersAreRefusedByName(): void
    {
        $generator = new class (BillingProcessor::NORMAL) extends GeneratorX12 {
            protected function partnerRecords(): array
            {
                return [['id' => '1', 'name' => 'First Partner'], ['id' => '2', 'name' => 'Second Partner']];
            }
        };

        $reason = $generator->refusalReason([$this->claim('1'), $this->claim('2')]);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('First Partner, Second Partner', $reason);
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unsetDirectories(): array
    {
        return [
            'never set' => [null],
            'cleared' => [''],
        ];
    }

    #[DataProvider('unsetDirectories')]
    public function testAPartnerWithoutALocalDirectoryUsesTheEdiDirectory(?string $directory): void
    {
        $generator = new class (BillingProcessor::NORMAL) extends GeneratorX12Direct {
            public ?string $directory = null;

            protected function partnerRecords(): array
            {
                return [['id' => '1', 'name' => 'First Partner', 'x12_sftp_local_dir' => $this->directory]];
            }
        };
        $generator->directory = $directory;

        $this->assertNull($generator->refusalReason([$this->claim('1')]));

        (new Filesystem())->remove($this->site . '/documents/edi');

        $this->assertNotNull($generator->refusalReason([$this->claim('1')]));
    }

    public function testAPartnerDirectoryThatCannotBeCreatedStillUsesEdiDirectory(): void
    {
        $generator = new class (BillingProcessor::NORMAL) extends GeneratorX12Direct {
            public string $directory = '';

            protected function partnerRecords(): array
            {
                return [['id' => '1', 'name' => 'First Partner', 'x12_sftp_local_dir' => $this->directory]];
            }
        };
        // A bad optional partner export folder must not refuse the run when edi/ is writable.
        (new Filesystem())->dumpFile($this->site . '/not-a-directory', '');
        $generator->directory = $this->site . '/not-a-directory/claims';

        $this->assertNull($generator->refusalReason([$this->claim('1')]));

        // Even an existing unwritable partner folder must not refuse the run when edi/ is writable.
        $unwritableDir = $this->site . '/readonly-partner';
        (new Filesystem())->mkdir($unwritableDir, 0500);
        try {
            $generator->directory = $unwritableDir;
            $this->assertNull($generator->refusalReason([$this->claim('1')]));
        } finally {
            chmod($unwritableDir, 0700);
        }

        (new Filesystem())->remove($this->site . '/documents/edi');

        $this->assertNotNull($generator->refusalReason([$this->claim('1')]));
    }

    public function testADirectoryWithoutSearchPermissionIsRefused(): void
    {
        $directory = $this->site . '/documents/edi';
        chmod($directory, 0600);
        clearstatcache();
        try {
            if (PHP_OS_FAMILY === 'Windows' || is_executable($directory)) {
                $this->markTestSkipped('Needs a system and user that enforce search permission.');
            }
            $this->assertNotNull((new GeneratorX12(BillingProcessor::NORMAL))->refusalReason([$this->claim('1')]));
        } finally {
            chmod($directory, 0700);
        }
    }

    public function testARunWhoseFileWasNotWrittenDoesNotSayItIsBeingSent(): void
    {
        OEGlobalsBag::getInstance()->set('auto_sftp_claims_to_x12_partner', true);
        $batch = $this->createStub(BillingClaimBatch::class);
        $batch->method('getBatContent')->willReturn("PROBE~\n");
        $batch->method('write_batch_file')->willReturn(false);
        $generator = new class (BillingProcessor::NORMAL) extends GeneratorX12Direct {
            public function useBatch(BillingClaimBatch $batch): void
            {
                $this->x12_partners = ['1' => ['name' => 'First Partner']];
                $this->x12_partner_batches = ['1' => $batch];
            }
        };
        $generator->useBatch($batch);

        ob_start();
        try {
            $generator->completeToFile([]);
        } finally {
            $output = (string) ob_get_clean();
            OEGlobalsBag::getInstance()->set('auto_sftp_claims_to_x12_partner', false);
        }

        $this->assertStringContainsString('Error Generating Batch File', $output);
        $this->assertStringNotContainsString('Sending Claims', $output);
    }

    public function testAPartlyWrittenBatchFileIsAFailure(): void
    {
        $batch = new BillingClaimBatch('.txt', ['claims' => [(object) ['action' => 'validate']]]);
        // Set the content directly: append_claim() only takes a complete X12 envelope.
        (new \ReflectionProperty(BillingClaimBatch::class, 'bat_content'))->setValue($batch, "PROBE~\n");
        $this->assertTrue($batch->write_batch_file());

        $wrapper = new class {
            /** @var resource|null */
            public $context;
            private bool $written = false;

            public function stream_open(): bool
            {
                return true;
            }

            // Takes a few bytes once, then nothing, as a full disk does.
            public function stream_write(string $data): int
            {
                $taken = $this->written ? 0 : min(3, strlen($data));
                $this->written = true;

                return $taken;
            }
        };
        stream_wrapper_register('shortwrite', $wrapper::class);
        try {
            $batch->setBatFiledir('shortwrite://edi');
            $this->assertFalse($batch->write_batch_file());
        } finally {
            stream_wrapper_unregister('shortwrite');
        }
    }

    private function claim(string $partner): BillingClaim
    {
        $claim = $this->createStub(BillingClaim::class);
        $claim->method('getPartner')->willReturn($partner);

        return $claim;
    }
}
