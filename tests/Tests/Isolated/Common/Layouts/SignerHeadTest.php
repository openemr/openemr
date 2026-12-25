<?php

/**
 * Isolated SignerHead Test
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Layouts;

use OpenEMR\Common\Layouts\SignerHead;
use PHPUnit\Framework\TestCase;

final class SignerHeadTest extends TestCase
{
    public function testLoadsSignaturePadFromPublicAssetsBeforeTheSignerApi(): void
    {
        $head = new SignerHead('/openemr', '/openemr/public/assets', '108');

        $this->assertSame(
            <<<'HTML'
            <link href="/openemr/portal/sign/css/signer_modal.css?v=108" rel="stylesheet"/>
            <script src="/openemr/public/assets/signature_pad/dist/signature_pad.umd.js?v=108"></script>
            <script src="/openemr/portal/sign/assets/signer_api.js?v=108"></script>
            HTML,
            $head->render(),
        );
    }

    public function testEscapesItsInputs(): void
    {
        $html = (new SignerHead('/a"b', '/c"d', '1"2'))->render();

        $this->assertStringContainsString('href="/a&quot;b/portal/sign/css/signer_modal.css?v=1%222"', $html);
        $this->assertStringContainsString('src="/c&quot;d/signature_pad/dist/signature_pad.umd.js?v=1%222"', $html);
    }
}
