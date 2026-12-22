<?php

/**
 * The barcode symbologies OpenEMR draws, each encoded by mPDF's barcode classes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Barcode;

use Composer\Pcre\Preg;
use Mpdf\Barcode\BarcodeInterface;
use Mpdf\Barcode\Code128;

enum BarcodeType
{
    /** Code 128 with code set B: printable ASCII, upper and lower case. */
    case Code128B;

    public function canEncode(string $text): bool
    {
        return match ($this) {
            self::Code128B => Preg::isMatch('/^[\x20-\x7E]*\z/', $text),
        };
    }

    /** @throws \InvalidArgumentException when canEncode() refuses the text */
    public function encode(string $text): BarcodeInterface
    {
        if (!$this->canEncode($text)) {
            throw new \InvalidArgumentException(sprintf('%s cannot encode the given text', $this->name));
        }
        // mPDF decodes character references such as &#65; before encoding; escaping
        // each & as one it decodes back to & keeps the text literal.
        $literal = str_replace('&', '&#x26;', $text);
        return match ($this) {
            self::Code128B => new Code128($literal, 'B'),
        };
    }
}
