<?php

/**
 * Thrown when a search names a parameter the resource, or one of the services that answer for it, doesn't support.
 *
 * FHIR R4 search, section 3.1.1.3.1, says servers SHOULD ignore such a parameter, because the client can see from
 * the Bundle's self link which parameters were used. Our self link doesn't list them, so ignoring one would widen
 * the search without the client knowing. The search is refused instead, naming the parameter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Search;

final class UnsupportedSearchParameterException extends SearchFieldException
{
}
