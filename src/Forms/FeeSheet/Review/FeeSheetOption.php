<?php

/**
 * Object representing the code, description and price for a fee sheet option
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2013 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2013 OEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\FeeSheet\Review;

/**
 * Object representing the code,description and price for a fee sheet option
 * (typically a procedure code).
 */
class FeeSheetOption
{
    public function __construct(public $code, public $code_type, public $description, public $price, public $category)
    {
        if ($this->price == null) {
            $this->price = xl("Not Specified");
        }
    }
    public $fee_display;
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(FeeSheetOption::class, 'fee_sheet_option');
