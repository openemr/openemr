<?php

/**
 * Render the dashboard photo card for a synthetic patient with mixed documents.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class PatientPhotoCardTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    public function testPhotoIsCenteredWithoutHidingOtherDocumentLabels(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);

        // The stock categories are Patient Photograph (10) and Patient ID card (5).
        $pixel = Base64::decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        $documents = [
            [10, 'portrait.png', $pixel],
            [5, 'card.png', $pixel],
            [10, 'description.txt', 'Photo description'],
        ];
        foreach ($documents as [$category, $filename, $contents]) {
            $upload = $admin->post($this->baseUrl . '/library/ajax/upload.php', [
                'query' => ['patient_id' => $pid, 'parent_id' => $category, 'csrf_token_form' => $token],
                'multipart' => [['name' => 'file', 'filename' => $filename, 'contents' => $contents]],
            ]);
            self::assertSame(200, $upload->getStatusCode());
        }

        $response = $admin->get($this->baseUrl . '/interface/patient_file/summary/demographics.php');
        self::assertSame(200, $response->getStatusCode());
        $page = new Crawler((string)$response->getBody());
        $photo = $page->filterXPath('//img[@alt="Patient Photograph:portrait.png"]/ancestor::table[1]');
        self::assertCount(1, $photo);
        self::assertStringContainsString('mx-auto', $photo->attr('class') ?? '');
        self::assertSame('', $photo->text());
        $src = $photo->filterXPath('descendant::img')->attr('src') ?? '';
        self::assertMatchesRegularExpression('~/controller[.]php[?]document&retrieve&patient_id=' . preg_quote($pid, '~') . '&document_id=[0-9]+&as_file=false$~', $src);
        self::assertSame($src . '&original_file=true&disable_exit=false&show_original=true', $photo->filterXPath('descendant::a')->attr('href'));
        $card = $page->filterXPath('//img[@alt="Patient ID card:card.png"]/ancestor::table[1]');
        self::assertMatchesRegularExpression('/Patient ID card\s+card\.png/u', $card->text());
        self::assertStringContainsString('Patient Photograph - description.txt', $page->text());
    }
}
