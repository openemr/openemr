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

use Composer\Pcre\Preg;
use OpenEMR\Common\Http\NginxDocumentLocation;
use PHPUnit\Framework\TestCase;

class NginxDocumentLocationTest extends TestCase
{
    public function testPatternMatchesOneSiteDirectory(): void
    {
        $pattern = NginxDocumentLocation::pattern();

        $this->assertSame('location ~* (^|/)sites/[^/]+/(documents|edi|era)(/|$) {', $pattern);
        $this->assertStringNotContainsString('^/sites/*/', $pattern);
    }

    public function testRootSubdirectoryBareDirectoryAndPrefixLookalikes(): void
    {
        $pattern = NginxDocumentLocation::pattern();
        $matched = Preg::match('/^location ~\* (\S+) \{$/', $pattern, $matches);
        $this->assertSame(1, $matched);
        $regex = '#' . $matches[1] . '#i';

        $shouldMatch = [
            '/sites/default/documents',
            '/sites/default/documents/',
            '/sites/default/documents/1/note.pdf',
            '/sites/default/DOCUMENTS/1/note.pdf',
            '/sites/default/edi',
            '/sites/default/edi/claim.x12',
            '/sites/default/era',
            '/sites/default/era/remit.txt',
            '/openemr/sites/default/documents/x.pdf',
            '/openemr/sites/default/documents',
            '/a/b/sites/clinic1/era/remit.txt',
        ];
        foreach ($shouldMatch as $uri) {
            $this->assertMatchesRegularExpression($regex, $uri, "Expected pattern to match {$uri}");
        }

        $shouldNotMatch = [
            '/sites/default/documents_public/x',
            '/openemr/sites/default/documents_public/foo.png',
            '/sites/default/edition/foo.txt',
            '/sites/default/erase/foo.txt',
            '/sites/a/b/documents/file.pdf',
            '/sites//documents/file.pdf',
            '/mysites/default/documents/file.pdf',
            '/sites/default/images/logo.png',
        ];
        foreach ($shouldNotMatch as $uri) {
            $this->assertDoesNotMatchRegularExpression($regex, $uri, "Expected pattern NOT to match {$uri}");
        }
    }

    public function testNoteSaysTheRegexLocationComesFirst(): void
    {
        $note = NginxDocumentLocation::orderingNote();

        $this->assertStringContainsString('first matching regex location', $note);
        $this->assertStringContainsString('before any other regex location', $note);
        $this->assertStringContainsString('^~', $note);
        $this->assertStringContainsString('exact match', $note);
    }

    public function testTheShippedConfigsDenyBeforeStaticFilesAndPhp(): void
    {
        $root = dirname(__DIR__, 5);
        $paths = [
            $root . '/ci/nginx/nginx.conf',
            $root . '/docker/library/dockers/dev-nginx/nginx.conf',
        ];
        foreach ($paths as $path) {
            $text = (new \Symfony\Component\Filesystem\Filesystem())->readFile($path);
            $deny = strpos($text, 'location ~* (^|/)sites/[^/]+/(documents|edi|era)(/|$) {');
            $static = strpos($text, 'location ~* \.(js|css|png|jpg|jpeg|gif|ico)$');
            $php = strpos($text, 'location ~* \.php$');
            $this->assertNotFalse($deny);
            $this->assertNotFalse($static);
            $this->assertNotFalse($php);
            $this->assertLessThan($static, $deny);
            $this->assertLessThan($php, $deny);
        }
    }
}
