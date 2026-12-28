<?php

/**
 * The nginx location that denies direct web access to site documents.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

/**
 * nginx keeps the first matching regex location.
 *
 * The documents location has to precede the regex locations for static
 * files and PHP, or a request for a file under documents, edi, or era
 * is served by whichever of those locations appears first.
 */
final class NginxDocumentLocation
{
    public static function pattern(): string
    {
        return 'location ~* (^|/)sites/[^/]+/(documents|edi|era)(/|$) {';
    }

    public static function orderingNote(): string
    {
        return 'nginx keeps the first matching regex location. '
            . 'Put this documents location before any other regex location, including static files and PHP. '
            . 'An exact match or a ^~ prefix is chosen before every regex, '
            . 'so neither may match a documents, edi, or era URL.';
    }
}
