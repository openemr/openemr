<?php

/**
 * Adds the security headers to pages that do not return a Response
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http\SecurityHeaders;

use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Transitional: most pages echo HTML and never reach the Symfony kernel, where
 * SecurityHeadersSubscriber does this job. Delete this class once they do.
 */
final readonly class LegacySecurityHeaders
{
    public function __construct(private SecurityHeaderPolicy $policy)
    {
    }

    /**
     * PHP runs the callback as it sends the headers, after the page has set its
     * own, so each header goes out once. Calling this again is harmless.
     *
     * For a page with no body, PHP sends the headers only after its extensions
     * have shut down, when a callback that uses one can crash the server. The
     * shutdown function finishes the job while that is still safe.
     */
    public function register(): void
    {
        header_register_callback($this->sendMissing(...));
        register_shutdown_function($this->finish(...));
    }

    private function finish(): void
    {
        if (headers_sent()) {
            return;
        }

        $this->sendMissing();
        // PHP keeps one callback and cannot remove it, so replace it.
        header_register_callback(static function (): void {
        });
    }

    private function sendMissing(): void
    {
        foreach ($this->missingFrom(headers_list()) as $name => $value) {
            // These pages never build a Response that could carry the header.
            // @phpstan-ignore openemr.forbiddenDirectOutput
            header(sprintf('%s: %s', $name, $value));
        }
    }

    /**
     * @param list<string> $headerLines as headers_list() returns them
     * @return array<string, string> value by header name
     */
    public function missingFrom(array $headerLines): array
    {
        $sent = new HeaderBag();
        foreach ($headerLines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $sent->set($name, trim($value), false);
        }

        return $this->policy->missingFrom($sent);
    }
}
