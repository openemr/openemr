<?php

/**
 * Check the same Office Note timestamp in the compact and full views.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class OfficeNoteTimestampTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    public function testNewNoteShowsTheSameTimestampInBothViews(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $body = 'Office note ' . self::letters();
        $url = $this->baseUrl . '/interface/main/onotes/office_comments_full.php';
        $fields = ['csrf_token_form' => $token, 'offset' => '0', 'active' => '1'];
        $response = $admin->post($url, ['form_params' => $fields + ['mode' => 'new', 'note' => $body]]);
        self::assertSame(200, $response->getStatusCode());
        $full = new Crawler((string)$response->getBody());
        $row = $full->filterXPath("//tr[td[normalize-space(.)='$body']]");
        self::assertCount(1, $row);
        $id = $row->filterXPath('//form')->attr('id');
        self::assertMatchesRegularExpression('/^toggleForm[0-9]+$/', $id ?? '');
        try {
            $timestamp = $row->filterXPath('//td')->eq(1)->text();
            self::assertMatchesRegularExpression('/\d{1,2}:\d{2}.*\(admin\)$/', $timestamp);

            $compact = $admin->get($this->baseUrl . '/interface/main/onotes/office_comments.php');
            self::assertSame(200, $compact->getStatusCode());
            $card = (new Crawler((string)$compact->getBody()))->filterXPath("//div[div[normalize-space(.)='$body']]");
            self::assertSame($timestamp, $card->filterXPath('//h6')->text());
        } finally {
            $admin->post($url, ['form_params' => $fields + [
                'mode' => 'delete', 'note_id' => substr((string)$id, strlen('toggleForm')),
            ]]);
        }
    }
}
