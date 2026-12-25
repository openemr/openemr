<?php

/**
 * Process-wide holder for the request being served.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

/**
 * Holds the one request object for the current PHP process.
 *
 * {@see HttpRestRequest::createFromGlobals()} rewrites
 * `$_GET['_REWRITE_COMMAND']` into `$_SERVER`, so a second call in the same
 * process builds from different input. Entry points that own a request call
 * {@see self::set()}; everything downstream, `interface/globals.php` included,
 * calls {@see self::get()} and receives that instance.
 *
 * A transitional seam for procedural scripts with no constructor to inject
 * into. Classes that can take a request through their constructor should.
 */
final class CurrentRequest
{
    private static ?HttpRestRequest $request = null;

    /**
     * The request being served, built from the superglobals on first use.
     */
    public static function get(): HttpRestRequest
    {
        return self::$request ??= HttpRestRequest::createFromGlobals();
    }

    /**
     * Adopt a request built by an entry point.
     *
     * Call this before anything downstream can reach {@see self::get()},
     * otherwise the lazy path wins and the two instances diverge.
     */
    public static function set(HttpRestRequest $request): void
    {
        self::$request = $request;
    }

    /**
     * Whether a request has been established, without building one.
     *
     * Lets callers distinguish "not yet set" from "set", which `get()` cannot
     * express because it always returns a request.
     */
    public static function has(): bool
    {
        return self::$request instanceof HttpRestRequest;
    }

    /**
     * Drop the held request so the next {@see self::get()} rebuilds it.
     *
     * Tests that mutate `$_GET`/`$_POST` between cases need this; nothing in
     * application code should.
     */
    public static function reset(): void
    {
        self::$request = null;
    }
}
