<?php

/**
 * Validates CouchDB document payload fields before decryption.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

use RuntimeException;

final class CouchDbDocumentPayload
{
    /**
     * CouchDB retrieve_doc() returns decoded JSON. A malformed document can put
     * an array or object in the data field; reject those before decryption.
     *
     * @throws RuntimeException When $data is an array or object
     */
    public static function requireStringPayload(mixed $data): mixed
    {
        if (is_array($data) || is_object($data)) {
            throw new RuntimeException('CouchDB document data is not a string');
        }

        return $data;
    }
}
