<?php

/**
 * Check the same Office Note timestamp in the compact and full views.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use DateTimeZone;
use Lcobucci\Clock\SystemClock;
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
        $clock = new SystemClock(new DateTimeZone(date_default_timezone_get()));
        $noteId = null;
        try {
            $before = $clock->now();
            $response = $admin->post($url, ['form_params' => $fields + ['mode' => 'new', 'note' => $body]]);
            $after = $clock->now();
            self::assertSame(200, $response->getStatusCode());
            $full = new Crawler((string)$response->getBody());
            $row = $full->filterXPath("//tr[td[normalize-space(.)='$body']]");
            self::assertCount(1, $row);
            $id = $row->filterXPath('//form')->attr('id');
            self::assertMatchesRegularExpression('/^toggleForm[0-9]+$/', $id ?? '');
            $noteId = substr((string)$id, strlen('toggleForm'));
            $timestamp = $row->filterXPath('//td')->eq(1)->text();
            // The HTTP request can cross a minute boundary. Allow each site display format.
            $expected = [];
            foreach ([$before, $after] as $instant) {
                foreach (['Y-m-d', 'm/d/Y', 'd/m/Y'] as $dateFormat) {
                    $expected[] = $instant->format($dateFormat . ' H:i') . ' (admin)';
                    $expected[] = $instant->format($dateFormat . ' g:i a') . ' (admin)';
                }
            }
            self::assertContains($timestamp, $expected);

            $compact = $admin->get($this->baseUrl . '/interface/main/onotes/office_comments.php');
            self::assertSame(200, $compact->getStatusCode());
            $card = (new Crawler((string)$compact->getBody()))->filterXPath("//div[div[normalize-space(.)='$body']]");
            self::assertSame($timestamp, $card->filterXPath('//h6')->text());
        } finally {
            if ($noteId === null) {
                // The note may have been saved even if the redirect or row assertion failed.
                $page = new Crawler((string)$admin->get($url)->getBody());
                $ids = $page->filterXPath("//div[.//textarea[@name='note' and .='$body']]/input[@name='note_id']");
                if ($ids->count() === 1) {
                    $noteId = $ids->attr('value');
                }
            }
            if ($noteId !== null && ctype_digit($noteId)) {
                $admin->post($url, ['form_params' => $fields + ['mode' => 'delete', 'note_id' => $noteId]]);
            }
        }
    }
}
