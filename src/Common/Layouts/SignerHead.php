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
        $signDir = attr($this->webRoot) . '/portal/sign';
        $assetsDir = attr($this->assetsDir);
        $version = attr_url($this->assetVersion);

        return <<<HTML
        <link href="{$signDir}/css/signer_modal.css?v={$version}" rel="stylesheet"/>
        <script src="{$assetsDir}/signature_pad/dist/signature_pad.umd.js?v={$version}"></script>
        <script src="{$signDir}/assets/signer_api.js?v={$version}"></script>
        HTML;
    }
}
