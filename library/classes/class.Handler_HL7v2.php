<?php

/**
 * HL7 v2 message handler
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

    // $Id$
    // $Author$

class Handler_HL7v2
{
    public $parser;

    public function __construct($parser)
    {
        $this->parser = &$parser;
    }

    public function Type(): bool
    {
        return false;
    }

    //----- Internal methods

    public function _StripToNumeric($string): string
    {
        $target = '';
        for ($pos = 0; $pos < strlen((string) $string); $pos++) {
            switch (substr((string) $string, $pos, 1)) {
                case '0':
                case '1':
                case '2':
                case '3':
                case '4':
                case '5':
                case '6':
                case '7':
                case '8':
                case '9':
                                                                $target .= substr((string) $string, $pos, 1);
                    break;
                default: // do nothing
                    break;
            }
        }

        return $target;
    }
}
