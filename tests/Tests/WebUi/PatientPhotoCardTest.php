<?php

/**
 * Render the dashboard photo card for a synthetic patient with mixed documents.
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

final class PatientPhotoCardTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    public function testPhotoIsCenteredWithoutHidingOtherDocumentLabels(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);

        // The stock categories are Patient Photograph (10) and Patient ID card (5).
        $pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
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
        $card = $page->filterXPath('//img[@alt="Patient ID card:card.png"]/ancestor::table[1]');
        self::assertMatchesRegularExpression('/Patient ID card\s+card\.png/u', $card->text());
        self::assertStringContainsString('Patient Photograph - description.txt', $page->text());
    }
}
