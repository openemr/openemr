<?php

/**
 * Isolated tests for the parent report and result a child OBR references.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\ProcedureOrder;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\ProcedureOrder\LabOrderParentReference;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/library/translation.inc.php';

final class LabOrderParentReferenceIsolatedTest extends TestCase
{
    private bool $hadDisableTranslation = false;
    private bool $disableTranslation = false;

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->hadDisableTranslation = $globals->has('disable_translation');
        $this->disableTranslation = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadDisableTranslation) {
            $globals->set('disable_translation', $this->disableTranslation);
            return;
        }
        $globals->remove('disable_translation');
        unset($GLOBALS['disable_translation']);
    }

    private static function reference(string $obr29 = '', string $obr26 = ''): LabOrderParentReference
    {
        return LabOrderParentReference::fromObr($obr29, $obr26, '^', '|', '&');
    }

    #[Test]
    public function parentKeysAreReadWithEscapedComponents(): void
    {
        $reference = self::reference('1^PARENT&SUB', '2^3');

        $this->assertSame('PARENT^SUB', $reference->parentReportKey());
        $this->assertSame('2|3', $reference->parentResultKey());
    }

    #[Test]
    public function anAbsentParentReferenceHasNoKeys(): void
    {
        foreach (['', '0', '1^'] as $obr29) {
            $reference = self::reference($obr29);

            $this->assertSame('', $reference->parentReportKey(), "OBR-29 '$obr29' has no report key");
            $this->assertSame('', $reference->parentResultKey(), "OBR-29 '$obr29' has no result key");
            $this->assertNull(
                $reference->unresolvedParentError(parentFound: false, hasOwnOrderNumber: false),
                "OBR-29 '$obr29' is not a parent reference"
            );
        }
    }

    #[Test]
    public function explicitNullComponentsAreTreatedAsEmpty(): void
    {
        foreach (['""', '""^""', '1^""'] as $obr29) {
            $reference = self::reference($obr29);

            $this->assertSame('', $reference->parentReportKey(), "OBR-29 '$obr29' has no report key");
            $this->assertNull(
                $reference->unresolvedParentError(parentFound: false, hasOwnOrderNumber: false),
                "OBR-29 '$obr29' is not a parent reference"
            );
        }

        $emptyResultKey = self::reference('1^PARENT', '')->parentResultKey();
        foreach (['', '""', '""^""'] as $obr26) {
            $reference = self::reference('1^PARENT', $obr26);

            $this->assertSame('PARENT', $reference->parentReportKey());
            $this->assertSame(
                $emptyResultKey,
                $reference->parentResultKey(),
                "OBR-26 '$obr26' matches an empty parent result"
            );
        }
    }

    #[Test]
    public function missingParentIsAnErrorOnlyWithoutOwnOrder(): void
    {
        $reference = self::reference('1^FILL-PARENT', '1^1');

        $this->assertSame(
            'Parent report not found in this patient group: FILL-PARENT',
            $reference->unresolvedParentError(parentFound: false, hasOwnOrderNumber: false)
        );
        $this->assertNull($reference->unresolvedParentError(parentFound: true, hasOwnOrderNumber: false));
        $this->assertNull($reference->unresolvedParentError(parentFound: false, hasOwnOrderNumber: true));
        $this->assertNull($reference->unresolvedParentError(parentFound: true, hasOwnOrderNumber: true));
    }
}
