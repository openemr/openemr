<?php

/**
 * Head markup that loads the signature pad on layout-based forms.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Layouts;

use OpenEMR\Common\Http\QueryString;

final readonly class SignerHead
{
    public function __construct(
        private string $webRoot,
        private string $assetsDir,
        private string $assetVersion,
    ) {
    }

    /** signature_pad comes first because signer_api.js uses its SignaturePad global. */
    public function render(): string
    {
        $signDir = $this->webRoot . '/portal/sign';
        $version = ['v' => $this->assetVersion];
        $modalCss = attr($signDir . '/css/signer_modal.css?' . QueryString::build($version));
        $signaturePad = attr($this->assetsDir . '/signature_pad/dist/signature_pad.umd.js?' . QueryString::build($version));
        $signerApi = attr($signDir . '/assets/signer_api.js?' . QueryString::build($version));

        return <<<HTML
        <link href="{$modalCss}" rel="stylesheet"/>
        <script src="{$signaturePad}"></script>
        <script src="{$signerApi}"></script>
        HTML;
    }
}
