<?php

/**
 * Status and message returned by an ESign controller action
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Medical Information Integration, LLC
 * @copyright Copyright (c) 2013 OEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace ESign;

class Response
{
    public $formId;
    public $formDir;
    public $encounterId;
    public $locked;
    public $editButtonHtml;

    public function __construct(public $status, public $message)
    {
    }
}
