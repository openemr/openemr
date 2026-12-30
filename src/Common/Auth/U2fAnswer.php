<?php

/**
 * Parse the browser's answer to a U2F login challenge.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Utils\Json;

final class U2fAnswer
{
    private const SIGNED_FIELDS = ['clientData', 'keyHandle', 'signatureData'];

    /**
     * The answer as the object u2flib_server\U2F::doAuthenticate() reads, or
     * null when $json is not a U2F answer. The library throws errors other
     * than u2flib_server\Error for other shapes, which the login page does
     * not catch.
     */
    public static function decode(string $json): ?\stdClass
    {
        try {
            $data = Json::decode($json);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $answer = new \stdClass();
        $errorCode = $data['errorCode'] ?? 0;
        if (!is_int($errorCode)) {
            return null;
        }
        if ($errorCode !== 0) {
            // The browser reports why the key did not sign; the library turns that into an Error.
            $answer->errorCode = $errorCode;
            return $answer;
        }
        foreach (self::SIGNED_FIELDS as $field) {
            $value = $data[$field] ?? null;
            if (!is_string($value)) {
                return null;
            }
            $answer->{$field} = $value;
        }
        return $answer;
    }
}
