<?php

/**
 * Manual ERA uploads are offered for processing only after a complete parse.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

final class ManualEraReplacementTest extends TestCase
{
    public function testIncompleteCorrectionDoesNotOfferEarlierClaimsForPosting(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP', true) === '1') {
            self::markTestSkipped('Requires the authenticated WebUI test server.');
        }
        $base = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $http = new Client(['cookies' => new CookieJar(), 'verify' => false, 'http_errors' => false, 'timeout' => 30]);
        $http->get($base . '/interface/login/login.php?site=default');
        $login = $http->post($base . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => ['authUser' => 'admin', 'clearPass' => 'pass', 'languageChoice' => '1', 'new_login_session_management' => '1'],
        ]);
        self::assertSame(1, Preg::match('/var csrf_token_js = "([0-9a-f]+)"/', (string) $login->getBody(), $matches));
        $csrfToken = $matches[1] ?? null;
        self::assertIsString($csrfToken);
        $control = (string) random_int(100000000, 999999999);
        $partial = "ISA*00*          *00*          *ZZ*WEBUITEST      *ZZ*RECEIVER       *261020*1200*^*00501*$control*0*T*:~"
            . "GS*HP*WEBUITEST*RECEIVER*20261020*1200*1*X*005010X221A1~"
            . "ST*835*0001~BPR*I*25.00*C*ACH************20261020~TRN*1*ORIGINAL*1234567890~N1*PR*FIXTURE~"
            . "N1*PE*TEST PROVIDER*XX*1234567890~LX*1~CLP*10-20*1*25.00*25.00*0*MC*ICN1~NM1*QC*1*DOE*JANE~"
            . "SVC*HC:99213*25.00*25.00~SE*10*0001~";
        $trailer = "GE*1*1~IEA*1*$control~";
        $upload = static function (string $contents) use ($http, $base, $csrfToken): string {
            $response = $http->post($base . '/interface/billing/sl_eob_search.php', [
                'multipart' => [
                    ['name' => 'csrf_token_form', 'contents' => $csrfToken],
                    ['name' => 'form_search', 'contents' => 'Upload'],
                    ['name' => 'form_erafile', 'contents' => $contents, 'filename' => 'correction.edi'],
                ],
            ]);
            self::assertSame(200, $response->getStatusCode());
            return (string) $response->getBody();
        };

        $first = $upload($partial . $trailer);
        self::assertStringContainsString('id="era-process"', $first);
        self::assertStringNotContainsString('was already uploaded', $first);
        $failed = $upload(str_replace('ORIGINAL', 'INCOMPLETE', $partial));
        self::assertStringContainsString('Premature end of ERA file', $failed);
        self::assertStringNotContainsString('id="era-process"', $failed);
        $corrected = $upload(str_replace('ORIGINAL', 'CORRECTED', $partial) . $trailer);
        self::assertStringContainsString('was already uploaded', $corrected);
        self::assertStringContainsString('id="era-process"', $corrected);
    }
}
