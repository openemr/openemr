<?php

/**
 * OFX billing record validation tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Library\Classes;

use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../vendor/autoload.php';

final class OFXTest extends TestCase
{
    private bool $hadOriginalSiteDir;

    private string $originalSiteDir;

    private bool $hadOriginalConfig;

    private array $originalConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $globals = OEGlobalsBag::getInstance();
        $this->hadOriginalSiteDir = $globals->has('OE_SITE_DIR');
        $this->originalSiteDir = $this->hadOriginalSiteDir ? $globals->getString('OE_SITE_DIR') : '';
        $globals->set('OE_SITE_DIR', dirname(__DIR__, 5) . '/sites/default');
        require_once __DIR__ . '/../../../../../library/classes/OFX.class.php';

        $this->hadOriginalConfig = $globals->has('oer_config');
        $originalConfig = $this->hadOriginalConfig ? $globals->get('oer_config') : [];
        if (!is_array($originalConfig)) {
            throw new \LogicException('The OFX test requires an array configuration.');
        }
        $this->originalConfig = $originalConfig;
        $globals->set('oer_config', [
            'ofx' => [
                'bankid' => '123456789',
                'acctid' => '1234567890',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadOriginalConfig) {
            $globals->set('oer_config', $this->originalConfig);
        } else {
            $globals->remove('oer_config');
        }
        if ($this->hadOriginalSiteDir) {
            $globals->set('OE_SITE_DIR', $this->originalSiteDir);
        } else {
            $globals->remove('OE_SITE_DIR');
        }

        parent::tearDown();
    }

    public function testGetOfxRejectsAnEmptyBillingArray(): void
    {
        $ofx = new \OFX([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot generate OFX without billing records.');

        $ofx->get_OFX();
    }

    public function testGetOfxRejectsAnUnparseableBillDate(): void
    {
        $ofx = new \OFX([
            [
                'bill_date' => 'not-a-date',
                'pid' => 1,
                'encounter' => 1,
                'code_type' => 'CPT4',
                'fee' => 10.00,
                'code' => '99213',
                'name' => 'Patient',
            ],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot generate OFX with an invalid bill date.');

        $ofx->get_OFX();
    }

    public function testGetOfxRejectsAnUnparseableDateInALaterRecord(): void
    {
        $ofx = new \OFX([
            [
                'bill_date' => '2026-11-29',
                'pid' => 1,
                'encounter' => 1,
                'code_type' => 'ICD9',
            ],
            [
                'bill_date' => 'not-a-date',
                'pid' => 2,
                'encounter' => 2,
                'code_type' => 'CPT4',
            ],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot generate OFX with an invalid bill date.');

        $ofx->get_OFX();
    }
}
