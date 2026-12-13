<?php

/**
 * Check the accessible names and submitted state of the Clinical report sort options.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Reports;

use Dom\HTMLDocument;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Twig\TwigExtension;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Reports\ClinicalReportSortOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

#[Group('isolated')]
#[Group('twig')]
final class ClinicalReportSortOptionsTest extends TestCase
{
    public function testOnlyTruthyPostedFieldsAreSelected(): void
    {
        $request = new HttpRestRequest(['lab_results' => 'on'], [
            'form_pt_age' => 'on',
            'ndc_no' => '0',
            'form_pt_name' => '',
            'communication_check' => '1',
            'other' => 'unrelated',
        ]);

        self::assertSame(
            ['form_pt_age', 'communication_check', 'other'],
            ClinicalReportSortOptions::selectedFields($request)
        );
    }

    public function testEachCaptionLabelsItsOwnCheckboxAndRetainsTheSelection(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 4) . '/templates'), ['autoescape' => false]);
        $globals = OEGlobalsBag::getInstance();
        $twig->addExtension(new TwigExtension($globals));
        $selected = ['form_pt_age', 'communication_check'];
        $hadTranslationSetting = $globals->has('disable_translation');
        $original = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
        try {
            $html = $twig->render('reports/clinical/sort_options.html.twig', ['selected' => $selected]);
        } finally {
            if ($hadTranslationSetting) {
                $globals->set('disable_translation', $original);
            } else {
                $globals->remove('disable_translation');
                unset($GLOBALS['disable_translation']);
            }
        }

        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        $expected = [
            'form_pt_name' => 'Patient Name',
            'form_pt_age' => 'Age',
            'form_diagnosis_allergy' => 'Allergies',
            'form_diagnosis_medprb' => 'Medical Problems',
            'form_drug' => 'Drug',
            'ndc_no' => 'NDC Number',
            'lab_results' => 'Lab Results',
            'communication_check' => 'Communication',
        ];

        self::assertCount(count($expected), $document->querySelectorAll('input[type="checkbox"]'));
        foreach ($expected as $name => $caption) {
            $checkbox = $document->querySelector('input[name="' . $name . '"]');
            self::assertNotNull($checkbox);
            self::assertSame(in_array($name, $selected, true), $checkbox->hasAttribute('checked'));
            self::assertNotEmpty($checkbox->id);
            self::assertSame($checkbox, $document->getElementById($checkbox->id));
            $label = $document->querySelector('label[for="' . $checkbox->id . '"]');
            self::assertSame($caption, $label?->textContent);
        }
    }
}
