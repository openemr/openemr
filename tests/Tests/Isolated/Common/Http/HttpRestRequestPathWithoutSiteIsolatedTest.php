<?php

/**
 * Isolated tests for HttpRestRequest::getRequestPathWithoutSite().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve Wiig <322563348+Steve-Wiig@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Steve Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\HttpRestRequest;
use PHPUnit\Framework\TestCase;

final class HttpRestRequestPathWithoutSiteIsolatedTest extends TestCase
{
    private function requestWithSite(string $path): HttpRestRequest
    {
        $request = new HttpRestRequest();
        $request->setRequestSite('default');
        $request->setRequestPath($path);
        return $request;
    }

    public function testSiteRootWithoutTrailingSlashReturnsRoot(): void
    {
        $this->assertSame('/', $this->requestWithSite('/default')->getRequestPathWithoutSite());
    }

    public function testSiteRootWithTrailingSlashReturnsRoot(): void
    {
        $this->assertSame('/', $this->requestWithSite('/default/')->getRequestPathWithoutSite());
    }

    public function testSubPathStripsSitePrefix(): void
    {
        $this->assertSame('/fhir/Patient', $this->requestWithSite('/default/fhir/Patient')->getRequestPathWithoutSite());
    }

    public function testNonSiteSingleSegmentIsPreserved(): void
    {
        $this->assertSame('/patient', $this->requestWithSite('/patient')->getRequestPathWithoutSite());
    }

    public function testEmptyPathReturnsNull(): void
    {
        $this->assertNull($this->requestWithSite('')->getRequestPathWithoutSite());
    }
}
