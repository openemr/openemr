<?php

/**
 * The Eye Exam page loads its shortcut and side panel scripts, and opens the side panel for a user
 * who left it open. The user, patient and encounter it adds cannot be removed through the UI.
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
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class EyeMagFormPageTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    public function testPageLoadsItsScriptsAndRemembersTheSidePanel(): void
    {
        $this->requireWebserver();
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        // The form saves its layout per user, so use a new one rather than change admin's.
        $username = $this->addUser($admin, $adminToken, 'Administrators');
        [$user, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $pid = $this->addPatient($user, $token);
        $encounter = $this->addEncounter($user, $token, 'normal');

        $created = (string)$user->get($this->baseUrl . '/interface/patient_file/encounter/load_form.php', [
            'query' => ['formname' => 'eye_mag'],
        ])->getBody();
        $formId = u($created)->match('/view_form\.php\?formname=eye_mag&(?:amp;)?id=(\d+)/')[1] ?? null;
        self::assertIsString($formId, 'eye exam added: ' . $created);
        $query = ['formname' => 'eye_mag', 'id' => $formId, 'pid' => $pid, 'encounter' => $encounter];

        $page = $this->openExam($user, $query);
        self::assertCount(1, $page->filterXPath('//script[contains(@src, "/hotkeys-js/")]'));
        self::assertCount(1, $page->filterXPath('//script[@type="module"][contains(@src, "/public/js/eye-exam/exam-form.js")]'));
        self::assertCount(1, $page->filterXPath('//link[@rel="stylesheet"][contains(@href, "/public/css/eye-exam.css")]'));
        self::assertSame('panel_side', $page->filterXPath('//*[@id="right-panel"]')->attr('class'));

        $saved = $user->post($this->baseUrl . '/interface/forms/eye_mag/save.php?mode=update', ['form_params' => [
            'AJAX_PREFS' => '1',
            'PREFS_PANEL_RIGHT' => '1',
        ]]);
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame(
            'panel_side panel_side_open',
            $this->openExam($user, $query)->filterXPath('//*[@id="right-panel"]')->attr('class')
        );

        // The history entry page sits in a frame of the form.
        $issue = $user->get($this->baseUrl . '/interface/forms/eye_mag/a_issue.php', ['query' => [
            'form_type' => 'POH', 'pid' => $pid, 'encounter' => $encounter, 'form_id' => $formId,
        ]]);
        self::assertSame(200, $issue->getStatusCode());
        self::assertCount(1, (new Crawler((string)$issue->getBody()))->filterXPath('//script[contains(@src, "/library/dialog.js")]'));
    }

    /**
     * @param array<string, string> $query
     */
    private function openExam(Client $user, array $query): Crawler
    {
        $response = $user->get($this->baseUrl . '/interface/patient_file/encounter/view_form.php', ['query' => $query]);
        self::assertSame(200, $response->getStatusCode());
        return new Crawler((string)$response->getBody());
    }
}
