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
        $settings = new Crawler((string) $admin->get($this->baseUrl . '/interface/super/edit_globals.php?mode=user')->getBody());
        $selected = static function (string $label) use ($settings): string {
            $value = $settings->filterXPath(
                '//div[contains(@class, "form-group")][div[normalize-space(.) = "' . $label . '"]]//select/option[@selected]'
            )->attr('value');
            self::assertIsString($value, $label);
            return $value;
        };
        $dateFormat = match ($selected('Date Display Format')) {
            '0' => 'Y-m-d',
            '1' => 'm/d/Y',
            '2' => 'd/m/Y',
            default => self::fail('Unknown date display format'),
        };
        $timeFormat = match ($selected('Time Display Format')) {
            '0' => 'H:i',
            '1' => 'g:i a',
            default => self::fail('Unknown time display format'),
        };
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
            // The POST can span several minutes. Only the signed-in user's configured format is valid.
            $expected = [];
            $last = intdiv($after->getTimestamp(), 60);
            for ($minute = intdiv($before->getTimestamp(), 60); $minute <= $last; ++$minute) {
                $expected[] = $before->setTimestamp($minute * 60)->format($dateFormat . ' ' . $timeFormat) . ' (admin)';
            }
            self::assertContains($timestamp, $expected);

            // The All view uses a separate query without an activity filter.
            $all = $admin->get($url . '?active=-1&offset=0');
            self::assertSame(200, $all->getStatusCode());
            $page = new Crawler((string) $all->getBody(), $url);
            $noteRow = "//tr[td[normalize-space(.)='$body']]";
            $allRow = $page->filterXPath($noteRow);
            // Newer inactive notes can push this row past the first page.
            $pagination = $page->filterXPath('//ul[contains(@class, "pagination")]')->first();
            foreach ($pagination->filterXPath('//li/a[number(.) > 1]')->links() as $link) {
                if ($allRow->count() > 0) {
                    break;
                }
                $next = $admin->get($link->getUri());
                self::assertSame(200, $next->getStatusCode());
                $allRow = (new Crawler((string) $next->getBody()))->filterXPath($noteRow);
            }
            self::assertCount(1, $allRow);
            self::assertSame($timestamp, $allRow->filterXPath('//td')->eq(1)->text());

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
