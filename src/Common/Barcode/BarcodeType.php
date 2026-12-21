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

use Mpdf\Barcode\BarcodeException;
use Mpdf\Barcode\BarcodeInterface;
use Mpdf\Barcode\Code128;

enum BarcodeType
{
    /** Code 128 with code set B: printable ASCII, upper and lower case. */
    case Code128B;

    /** @throws BarcodeException when the text has a character the symbology can't encode */
    public function encode(string $text): BarcodeInterface
    {
        return match ($this) {
            self::Code128B => new Code128($text, 'B'),
        };
    }
}
