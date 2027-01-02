<?php

/**
 * Isolated tests verifying security header directives in bundled Docker Apache configs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Docker;

use Composer\Pcre\Preg;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApacheSecurityHeadersConfigTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function configFiles(): array
    {
        $root = dirname(__DIR__, 4);
        return [
            'release' => [$root . '/docker/release/openemr.conf'],
            'flex'    => [$root . '/docker/flex/openemr.conf'],
            'binary'  => [$root . '/docker/binary/openemr.conf'],
        ];
    }

    #[DataProvider('configFiles')]
    public function testHstsOmitsIncludeSubDomainsAndPreload(string $path): void
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        self::assertMatchesRegularExpression(
            '/^Header\s+set\s+Strict-Transport-Security\s+"max-age=31536000"\s*$/m',
            $contents
        );
        self::assertDoesNotMatchRegularExpression(
            '/^Header\s+.*Strict-Transport-Security.*(includeSubDomains|preload)/mi',
            $contents
        );
    }

    #[DataProvider('configFiles')]
    public function testXXssProtectionIsRemoved(string $path): void
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        self::assertDoesNotMatchRegularExpression('/X-XSS-Protection/i', $contents);
    }

    #[DataProvider('configFiles')]
    public function testNosniffIsScopedToStaticFilesOnly(string $path): void
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        $matched = Preg::isMatch(
            '/<FilesMatch\s+"([^"]+)">\s*Header\s+setifempty\s+X-Content-Type-Options\s+"nosniff"\s*<\/FilesMatch>/s',
            $contents,
            $matches
        );
        self::assertTrue($matched, 'Expected a <FilesMatch> block setting X-Content-Type-Options nosniff');

        $pattern = '/' . str_replace('/', '\/', $matches[1]) . '/';
        self::assertTrue(Preg::isMatch($pattern, 'app.js'));
        self::assertTrue(Preg::isMatch($pattern, 'theme.css'));
        self::assertTrue(Preg::isMatch($pattern, 'logo.PNG'));
        self::assertTrue(Preg::isMatch($pattern, 'app.min.js'));
        self::assertFalse(Preg::isMatch($pattern, 'index.php'));
        self::assertFalse(Preg::isMatch($pattern, 'INDEX.PHP'));
        self::assertFalse(Preg::isMatch($pattern, 'foo.bar.php'));
        self::assertTrue(Preg::isMatch($pattern, 'README'));
        self::assertTrue(Preg::isMatch($pattern, 'LICENSE'));
    }
}
