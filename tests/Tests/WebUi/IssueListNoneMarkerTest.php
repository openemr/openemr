<?php

/**
 * The issue list "None" checkbox is saved only for the open patient, and only for a user who may
 * change that issue type.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

final class IssueListNoneMarkerTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    private function markNone(Client $http, string $token, string $pid): ResponseInterface
    {
        return $http->post($this->baseUrl . '/library/ajax/lists_touch.php', ['form_params' => [
            'csrf_token_form' => $token, 'patient_id' => $pid, 'type' => 'allergy',
        ]]);
    }

    private function openPatient(Client $http, string $token, string $pid): void
    {
        $http->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid, 'csrf_token_form' => $token,
        ]]);
    }

    /**
     * Whether the patient's empty allergy list still offers its "None" checkbox.
     */
    private function isUnreviewed(string $pid): bool
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->openPatient($admin, $token, $pid);
        $page = $admin->get($this->baseUrl . '/interface/patient_file/summary/stats_full.php', ['query' => ['category' => 'allergy']]);
        $this->assertSame(200, $page->getStatusCode(), 'issue list opened');
        return (new Crawler((string)$page->getBody()))->filterXPath('//input[@id="allergy" and @type="checkbox"]')->count() === 1;
    }

    #[Test]
    public function noneIsSavedForTheOpenPatient(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $this->assertTrue($this->isUnreviewed($pid), 'a new patient has no reviewed list');

        $this->assertSame(200, $this->markNone($admin, $token, $pid)->getStatusCode());

        $this->assertFalse($this->isUnreviewed($pid), 'the list is reviewed');
    }

    #[Test]
    public function noneIsNotSavedForAnotherPatient(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $this->addPatient($admin, $token);

        $this->assertSame(403, $this->markNone($admin, $token, $pid)->getStatusCode());

        $this->assertTrue($this->isUnreviewed($pid), 'the list is still unreviewed');
    }

    #[Test]
    public function noneNeedsWritePermissionForTheIssueType(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $adminToken);
        [$front, $token] = $this->signIn($this->addUser($admin, $adminToken, 'Front Office'), self::CLINICIAN_PASSWORD);
        $this->openPatient($front, $token, $pid);

        $this->assertSame(403, $this->markNone($front, $token, $pid)->getStatusCode());

        $this->assertTrue($this->isUnreviewed($pid), 'the list is still unreviewed');
    }
}
