<?php

/**
 * Request parameters passed to an ESign controller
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

class Request
{
    protected $_params = [];

    public function __construct()
    {
        $this->parseParams();
    }

    public function getParam($key, $default = '')
    {
        return $this->_params[$key] ?? $default;
    }

    protected function parseParams()
    {
        foreach ($_REQUEST as $key => $value) {
            $this->_params[$key] = $value;
        }
    }
}
