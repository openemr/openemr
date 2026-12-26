<?php

/**
 * The nginx documents location and the order it has to appear in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\NginxDocumentLocation;
use PHPUnit\Framework\TestCase;

class NginxDocumentLocationTest extends TestCase
{
    public function testPatternMatchesOneSiteDirectory(): void
    {
        $pattern = NginxDocumentLocation::pattern();

        $this->assertSame('location ~* ^/sites/[^/]+/(documents|edi|era)/ {', $pattern);
        $this->assertStringNotContainsString('^/sites/*/', $pattern);
    }

    public function testNoteSaysTheRegexLocationComesFirst(): void
    {
        $note = NginxDocumentLocation::orderingNote();

        $this->assertStringContainsString('first matching regex location', $note);
        $this->assertStringContainsString('before any other regex location', $note);
    }
}
