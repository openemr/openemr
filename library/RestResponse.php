<?php

/**
 * HTTP response from the Maviq REST API
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010 Maviq <info@maviq.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Reminder\Maviq;

use OpenEMR\Common\Utils\XmlUtils;

class RestResponse
{
    public $ResponseXml;
    public $Url;
    public $QueryString;
    public $IsError;
    public $ErrorMessage;

    public function __construct($url, public $ResponseText, public $HttpStatus)
    {
        preg_match('/([^?]+)\??(.*)/', (string) $url, $matches);
        $this->Url = $matches[1];
        $this->QueryString = $matches[2];
        if ($this->HttpStatus != 204) {
            $this->ResponseXml = XmlUtils::tryLoadString((string) $this->ResponseText);
        }

        if ($this->IsError = ($this->HttpStatus >= 400)) {
            $this->ErrorMessage =
                (string)$this->ResponseXml->RestException->Message;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(RestResponse::class, 'RestResponse');
