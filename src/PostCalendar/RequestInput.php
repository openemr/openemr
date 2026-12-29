<?php

/**
 * Looks up PostCalendar's request parameters by name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PostCalendar;

use Symfony\Component\HttpFoundation\Request;

/**
 * The query string wins over the body, and the body over cookies. Values are
 * returned as sent: callers must validate and escape them.
 */
final readonly class RequestInput
{
    /** @var array<mixed> */
    private array $values;

    public function __construct(Request $request)
    {
        $this->values = $request->query->all() + $request->request->all() + $request->cookies->all();
    }

    /**
     * @return mixed a string, an array for parameters such as id[], or null when missing
     */
    public function get(string $name): mixed
    {
        return $this->values[$name] ?? null;
    }
}
